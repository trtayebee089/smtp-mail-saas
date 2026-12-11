<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class HealthController extends Controller
{
    public function live(): array
    {
        return ['ok' => true];
    }

    public function ready(): JsonResponse
    {
        $checks = [];
        try {
            DB::select('SELECT 1');
            $checks['database'] = 'ok';
        } catch (\Throwable $e) {
            $checks['database'] = $e->getMessage();
        }
        try {
            Redis::connection()->ping();
            $checks['redis'] = 'ok';
        } catch (\Throwable $e) {
            $checks['redis'] = $e->getMessage();
        }
        $ok = ! array_filter($checks, fn ($v) => $v !== 'ok');

        return response()->json(['ok' => $ok, 'checks' => $checks], $ok ? 200 : 503);
    }
}
