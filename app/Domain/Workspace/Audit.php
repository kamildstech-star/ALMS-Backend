<?php

namespace App\Domain\Workspace;

use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Audit
{
    public static function record(string $event, ?User $actor = null, ?Company $company = null, ?Request $request = null, array $metadata = []): void
    {
        DB::table('audit_logs')->insert([
            'company_id' => $company?->getKey(),
            'actor_id' => $actor?->getKey(),
            'event' => $event,
            'request_id' => ($request ?? (app()->bound('request') ? request() : null))?->attributes->get('request_id'),
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
