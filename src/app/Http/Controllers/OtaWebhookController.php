<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ChannelConnection;
use App\Models\Property;
use App\Services\Channels\ChannelManagerService;
use App\Services\Channels\OtaEventRejectedException;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OtaWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        string $channelCode,
        string $propertyCode,
        ChannelManagerService $channelManager
    ): JsonResponse {
        $property = Property::findByPublicCode($propertyCode);

        if (! $property) {
            return response()->json(['error' => 'Invalid OTA webhook signature.'], 401);
        }

        $connection = ChannelConnection::withoutGlobalScopes()
            ->where('property_id', $property->id)
            ->whereRaw('LOWER(channel_code) = ?', [strtolower($channelCode)])
            ->where('is_active', true)
            ->first();

        if (! $connection) {
            return response()->json(['error' => 'Invalid OTA webhook signature.'], 401);
        }

        $expectedSecret = trim((string) ($connection->webhook_secret_encrypted ?? ''));
        if ($expectedSecret === '') {
            return response()->json(['error' => 'OTA webhook secret is not configured for this connection.'], 401);
        }

        $rawPayload = (string) $request->getContent();
        if (! $this->verifyRequestAuth($request, $rawPayload, $expectedSecret)) {
            return response()->json(['error' => 'Invalid OTA webhook signature.'], 401);
        }

        // A cancellation carries only the booking it cancels; anything else is a new booking.
        $event = $request->validate([
            'external_booking_id' => ['required', 'string', 'max:120'],
            'status' => ['nullable', 'in:confirmed,modified,cancelled'],
        ]);
        if (($event['status'] ?? 'confirmed') === 'cancelled') {
            try {
                $result = $channelManager->cancelReservation($property, $connection, $event['external_booking_id']);
            } catch (OtaEventRejectedException $e) {
                return response()->json(['error' => $e->getMessage()], $e->httpStatus);
            } catch (DomainException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }

            if ($result['status'] === 'cancelled') {
                $connection->update(['last_synced_at' => now()]);
            }

            return response()->json($result, 200);
        }

        $validated = $request->validate([
            'external_booking_id' => ['required', 'string', 'max:120'],
            'external_room_id' => ['required', 'string', 'max:80'],
            'external_rate_id' => ['required', 'string', 'max:80'],
            'check_in' => ['required', 'date_format:Y-m-d'],
            'check_out' => ['required', 'date_format:Y-m-d', 'after:check_in'],
            'adults' => ['nullable', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:20'],
            'currency' => ['nullable', 'string', 'size:3'],
            'total_minor' => ['required', 'integer', 'min:0'],
            'guest' => ['required', 'array'],
            'guest.first_name' => ['required', 'string', 'max:100'],
            'guest.last_name' => ['nullable', 'string', 'max:100'],
            'guest.email' => ['nullable', 'email', 'max:150'],
            'guest.phone' => ['nullable', 'string', 'max:40'],
            'guest.nationality_code' => ['nullable', 'string', 'max:3'],
        ]);

        if (($event['status'] ?? 'confirmed') === 'modified') {
            try {
                $result = $channelManager->modifyReservation($property, $connection, $validated);
            } catch (OtaEventRejectedException $e) {
                return response()->json(['error' => $e->getMessage()], $e->httpStatus);
            } catch (DomainException $e) {
                return response()->json(['error' => $e->getMessage()], 422);
            }

            if ($result['status'] === 'modified') {
                $connection->update(['last_synced_at' => now()]);
            }

            return response()->json($result, 200);
        }

        try {
            $result = $channelManager->ingestReservation($property, $connection, $validated);

            if (! ($result['idempotent_skip'] ?? false)) {
                $connection->update(['last_synced_at' => now()]);
            }
        } catch (DomainException $e) {
            $msg = $e->getMessage();
            $status = str_contains(strtolower($msg), 'overbooking') ? 409 : 422;

            return response()->json(['error' => $msg], $status);
        }

        $httpStatus = ($result['idempotent_skip'] ?? false) ? 200 : 201;

        return response()->json($result, $httpStatus);
    }

    private function verifyRequestAuth(Request $request, string $rawPayload, string $secret): bool
    {
        $signatureHeader = trim((string) $request->header('X-Kala-Ota-Signature', ''));
        if ($signatureHeader !== '') {
            $received = str_starts_with($signatureHeader, 'sha256=')
                ? substr($signatureHeader, 7)
                : $signatureHeader;
            $expected = hash_hmac('sha256', $rawPayload, $secret);

            return hash_equals($expected, $received);
        }

        $tokenHeader = trim((string) $request->header('X-Kala-Ota-Secret', ''));
        if ($tokenHeader !== '') {
            return hash_equals($secret, $tokenHeader);
        }

        return false;
    }
}
