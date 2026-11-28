<?php

namespace FlexPay\Laravel\Http\Controllers;

use FlexPay\Laravel\Events\FlexPayPaymentCompleted;
use FlexPay\Laravel\Events\FlexPayPaymentFailed;
use FlexPay\Laravel\Models\FlexPayPayment;
use FlexPay\Laravel\Services\FlexPayService;
use FlexPay\Laravel\Support\FlexPayStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

class FlexPayWebhookController extends Controller
{
    /**
     * Traite les notifications asynchrones (callbacks) de FlexPay.
     */
    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();

        Log::info('FlexPay Webhook reçu', [
            'ip'          => $request->ip(),
            'orderNumber' => $payload['orderNumber'] ?? null,
            'reference'   => $payload['reference'] ?? null,
        ]);

        $orderNumber = $payload['orderNumber'] ?? null;
        $reference   = $payload['reference'] ?? null;
        $status      = (string) ($payload['status'] ?? ($payload['code'] ?? ''));
        $amount      = isset($payload['amount']) ? (float) $payload['amount'] : null;
        $channel     = $payload['channel'] ?? 'mobile_money';

        if (!$orderNumber && !$reference) {
            return response()->json(['status' => false, 'message' => 'Référence ou numéro de commande manquant'], 400);
        }

        $payment = FlexPayPayment::query()
            ->when($orderNumber, fn($q) => $q->where('order_number', $orderNumber))
            ->when(!$orderNumber && $reference, fn($q) => $q->where('reference', $reference))
            ->first();

        if (!$payment) {
            Log::warning('FlexPay Webhook : Transaction non trouvée', ['orderNumber' => $orderNumber, 'reference' => $reference]);
            return response()->json(['status' => false, 'message' => 'Transaction inconnue'], 404);
        }

        // Si la transaction est déjà marquée comme complétée (idempotence)
        if ($payment->status === FlexPayStatus::STATE_COMPLETED) {
            return response()->json(['status' => true, 'message' => 'Déjà traitée'], 200);
        }

        // Le corps du rappel n'est qu'un SIGNAL (n'importe qui peut l'envoyer) : la décision vient de la Check,
        // relue côté serveur (vérifié en production, RapyoPay, novembre 2026).
        $check = app(FlexPayService::class)->checkTransaction($payment->order_number ?: (string) $orderNumber);
        $status = $check['is_completed'] ? FlexPayStatus::COMPLETED : ($check['is_failed'] ? FlexPayStatus::FAILED : FlexPayStatus::PENDING);
        $amount = $check['amount'] ?? null;
        $channel = $check['channel'] ?? $channel;

        if (FlexPayStatus::isCompleted($status)) {
            // Montant et devise confirmés par FlexPay = ceux du paiement, sinon on NE crédite PAS et on laisse en
            // attente pour vérification manuelle (jamais d'échec automatique : le client a été débité).
            $checkCurrency = $check['currency'] ?? null; // absent de la vérification simulée
            $currencyMismatch = $checkCurrency !== null && isset($payment->currency)
                && strtoupper((string) $payment->currency) !== $checkCurrency;
            if ($amount === null || abs($amount - (float) $payment->amount) > 0.01 || $currencyMismatch) {
                Log::error('FlexPay Webhook : écart de montant ou de devise, paiement laissé en attente', [
                    'paiement' => $payment->id,
                    'attendu'  => $payment->amount,
                    'confirmé' => $amount,
                ]);
                return response()->json(['status' => true, 'message' => 'À vérifier manuellement'], 200);
            }

            $success = $payment->markAsCompleted($channel, $payload);
            if ($success) {
                event(new FlexPayPaymentCompleted($payment, $payload));
            }

            return response()->json(['status' => true, 'message' => 'Paiement validé avec succès'], 200);
        }

        if (FlexPayStatus::isFailed($status)) {
            $payment->markAsFailed("Échec notifié par webhook (code: $status)", $payload);
            event(new FlexPayPaymentFailed($payment, "Code statut: $status"));
            return response()->json(['status' => true, 'message' => 'Échec enregistré'], 200);
        }

        // Si statut en attente (code '2')
        return response()->json(['status' => true, 'message' => 'En attente de confirmation'], 200);
    }
}
