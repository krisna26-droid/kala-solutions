<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthCheckController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => 'ok',
            'redis' => 'ok',
        ];
        $healthy = true;

        try {
            DB::select('SELECT 1');
        } catch (Throwable $e) {
            $checks['database'] = 'failed';
            $healthy = false;
        }

        try {
            $pong = Redis::connection()->ping();
            $pongStr = is_bool($pong) ? ($pong ? 'PONG' : '') : strtoupper((string) $pong);
            if (! str_contains($pongStr, 'PONG')) {
                $checks['redis'] = 'failed';
                $healthy = false;
            }
        } catch (Throwable $e) {
            $checks['redis'] = 'failed';
            $healthy = false;
        }

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'app' => config('app.name', 'Kala Solutions PMS'),
            'timestamp' => now()->toIso8601String(),
            'checks' => $checks,
        ], $healthy ? 200 : 503);
    }
}
