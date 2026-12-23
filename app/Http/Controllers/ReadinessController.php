<?php

namespace App\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PDOException;

class ReadinessController
{
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $ready = Schema::hasTable('migrations') && Schema::hasTable('sessions');
            if ($ready) {
                $expected = array_map(
                    fn (string $path): string => pathinfo($path, PATHINFO_FILENAME),
                    glob(database_path('migrations/*.php')) ?: [],
                );
                $applied = DB::table('migrations')->pluck('migration')->all();
                $ready = $expected !== [] && array_diff($expected, $applied) === [];
            }
        } catch (QueryException|PDOException) {
            Log::warning('Readiness check could not reach database');
            $ready = false;
        }

        return $ready
            ? response()->json(['data' => ['status' => 'ready']])->header('Cache-Control', 'no-store')
            : response()->json([
                'message' => 'The service is not ready.',
                'code' => 'service_unavailable',
                'request_id' => $request->attributes->get('request_id'),
            ], 503)->header('Cache-Control', 'no-store');
    }
}
