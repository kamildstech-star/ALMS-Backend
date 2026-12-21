<?php

namespace App\Http\Middleware;

use App\Domain\Workspace\Access;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CompanyContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User && $request->hasSession(), 401);
        $id = $request->session()->get('company_id');
        $company = $id === null
            ? $user->companies()->orderBy('companies.id')->first()
            : $user->companies()->whereKey($id)->first();
        abort_unless($company !== null, 403);
        $request->attributes->set('company', $company);

        return Access::inCompany($company, function () use ($user, $request, $next): Response {
            Access::clearRoleRelations($user);
            try {
                abort_unless($user->can(Access::READ), 403);

                return $next($request);
            } finally {
                Access::clearRoleRelations($user);
            }
        });
    }
}
