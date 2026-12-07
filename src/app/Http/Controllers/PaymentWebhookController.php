<?php

namespace App\Http\Controllers;

use App\Services\Payments\PaymentGatewayService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        string $provider,
        PaymentGatewayService $paymentService,
        ?string $propertyCode = null
    ): JsonResponse {
        $rawPayload = (string) $request->getContent();
        $payload = $request->json()->all();

        $eventId = (string) (
            $request->header('X-Webhook-Event-Id')
            ?? $request->header('webhook-id')
            ?? ($payload['event_id'] ?? '')
            ?: hash('sha256', $provider . ':' . ($propertyCode ?? '') . ':' . $rawPayload)
        );

        $flatHeaders = [];
        foreach ($request->headers->all() as $key => $values) {
            $flatHeaders[$key] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
        }

        try {
            $result = $paymentService->handleWebhook(
                provider: $provider,
                eventId: $eventId,
                rawPayload: $rawPayload,
                headers: $flatHeaders,
                payload: $payload,
                propertyCode: $propertyCode
            );
        } catch (DomainException $e) {
            $status = str_contains(strtolower($e->getMessage()), 'signature') ? 401 : 422;

            return response()->json([
                'error' => $e->getMessage(),
            ], $status);
        }

        return response()->json($result, 200);
    }
}
