<?php

namespace App\Http\Controllers;

use App\Domain\Ledger\Ledger;
use App\Domain\Workspace\Access;
use App\Domain\Workspace\Audit;
use App\Http\Resources\ApiPage;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class WorkspaceController
{
    public function configuration(): JsonResponse
    {
        return $this->envelope(['password_reset_enabled' => SessionController::passwordResetEnabled()]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $company = $this->company($request);

        return $this->envelope([
            'user' => $user->only('id', 'name', 'email'),
            'company' => $this->settingsPayload($company),
            'roles' => $user->getRoleNames()->values(),
            'permissions' => $user->getAllPermissions()->pluck('name')->values(),
            'companies' => $user->companies()->orderBy('display_name')->get(['companies.id', 'companies.display_name'])->map->only('id', 'display_name'),
        ]);
    }

    public function selectCompany(Request $request): Response
    {
        $data = $request->validate(['company_id' => ['required', 'integer', 'min:1']]);
        $company = $request->user()->companies()->whereKey($data['company_id'])->first();
        abort_unless($company !== null, 403);
        $request->session()->put('company_id', $company->getKey());
        Audit::record('workspace.selected', $request->user(), $company, $request);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function settings(Request $request): JsonResponse
    {
        return $this->envelope($this->settingsPayload($this->company($request)));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()->can(Access::SETTINGS), 403);
        $company = $this->company($request);
        $data = $request->validate([
            'display_name' => ['sometimes', 'required', 'string', 'max:120'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'address' => ['sometimes', 'nullable', 'string', 'max:1200'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'currency' => ['sometimes', Rule::in(['PKR'])],
            'timezone' => ['sometimes', 'required', 'timezone:all', 'max:64'],
            'document_language' => ['sometimes', 'required', Rule::in(['en', 'ur'])],
            'invoice_prefix' => ['sometimes', 'required', 'string', 'max:16', 'regex:/^[A-Z0-9]+(?:-[A-Z0-9]+)*$/'],
        ]);
        DB::transaction(function () use ($company, $data, $request): void {
            (new Ledger)->lockCompany($company, $request->user(), Access::SETTINGS);
            $company->refresh()->fill($data);
            $changed = array_keys($company->getDirty());
            if ($changed !== []) {
                $company->save();
                Audit::record('company.settings_updated', $request->user(), $company, $request, ['fields' => $changed]);
            }
        });

        return $this->envelope($this->settingsPayload($company));
    }

    public function logo(Request $request): Response
    {
        $path = $this->company($request)->logo_path;
        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        abort_unless($request->user()->can(Access::SETTINGS), 403);
        $request->validate(['logo' => ['required', 'file', 'mimetypes:image/png,image/jpeg,image/webp', 'dimensions:max_width=2048,max_height=2048', 'max:2048']]);
        $company = $this->company($request);
        // Decode and encode a fresh raster; do not persist supplied metadata or trailing bytes.
        $image = @imagecreatefromstring($request->file('logo')->get());
        if ($image === false) {
            throw ValidationException::withMessages(['logo' => ['Upload a valid raster image.']]);
        }
        ob_start();
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $encoded = imagepng($image);
        $bytes = ob_get_clean();
        abort_unless($encoded && is_string($bytes) && strlen($bytes) <= 2 * 1024 * 1024, 422);
        $path = 'companies/'.$company->getKey().'/logos/'.Str::uuid().'.png';
        abort_unless(Storage::disk('local')->put($path, $bytes, 'private'), 503);
        try {
            $previous = DB::transaction(function () use ($company, $path, $request): ?string {
                (new Ledger)->lockCompany($company, $request->user(), Access::SETTINGS);
                $locked = Company::query()->lockForUpdate()->findOrFail($company->getKey());
                $previous = $locked->logo_path;
                $locked->forceFill(['logo_path' => $path])->save();
                Audit::record('company.logo_updated', $request->user(), $locked, $request);

                return $previous;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }
        if ($previous !== null) {
            Storage::disk('local')->delete($previous);
        }

        return $this->envelope($this->settingsPayload($company->refresh()));
    }

    public function users(Request $request): JsonResponse
    {
        abort_unless($request->user()->can(Access::USERS), 403);
        $params = $request->validate(['per_page' => ['sometimes', 'integer', 'between:1,'.ApiPage::MAX_PER_PAGE], 'page' => ['sometimes', 'integer', 'min:1']]);
        $page = $this->company($request)->users()->with('roles')->orderBy('users.id')->paginate((int) ($params['per_page'] ?? 20));
        $page->through(fn (User $user): array => $this->userPayload($user));

        return ApiPage::response($page)->header('Cache-Control', 'no-store');
    }

    public function createUser(Request $request): JsonResponse
    {
        abort_unless($request->user()->can(Access::USERS), 403);
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:254', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'max:72'],
            'role' => ['required', Rule::in(Access::USER_ROLES)],
        ]);
        abort_if($data['role'] === 'admin' && ! $request->user()->hasRole('owner'), 403);
        $company = $this->company($request);
        try {
            $user = DB::transaction(function () use ($company, $data, $request): User {
                (new Ledger)->lockCompany($company, $request->user(), Access::USERS);
                abort_if($data['role'] === 'admin' && ! $request->user()->hasRole('owner'), 403);
                $user = User::create(collect($data)->only('name', 'email', 'password')->all());
                $company->users()->attach($user);
                $user->assignRole($data['role']);
                Audit::record('workspace.user_created', $request->user(), $company, $request, ['user_id' => $user->getKey(), 'role' => $data['role']]);

                return $user;
            });
        } catch (QueryException $exception) {
            if (User::where('email', $data['email'])->exists()) {
                throw ValidationException::withMessages(['email' => ['Use a different email address.']]);
            }
            throw $exception;
        }

        return $this->envelope($this->userPayload($user), 201);
    }

    public function updateRole(Request $request, int $member): JsonResponse
    {
        abort_unless($request->user()->can(Access::USERS), 403);
        $data = $request->validate(['role' => ['required', Rule::in(Access::USER_ROLES)]]);
        $company = $this->company($request);
        $user = DB::transaction(function () use ($company, $member, $data, $request): User {
            (new Ledger)->lockCompany($company, $request->user(), Access::USERS);
            $user = $company->users()->whereKey($member)->lockForUpdate()->firstOrFail();
            abort_if($user->is($request->user()) || $user->hasRole('owner'), 403);
            abort_if(($user->hasRole('admin') || $data['role'] === 'admin') && ! $request->user()->hasRole('owner'), 403);
            $user->syncRoles([$data['role']]);
            Audit::record('workspace.role_updated', $request->user(), $company, $request, ['user_id' => $user->getKey(), 'role' => $data['role']]);

            return $user;
        });

        return $this->envelope($this->userPayload($user));
    }

    private function company(Request $request): Company
    {
        return $request->attributes->get('company');
    }

    private function envelope(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'no-store');
    }

    private function settingsPayload(Company $company): array
    {
        return $company->only('id', 'display_name', 'legal_name', 'address', 'phone', 'currency', 'timezone', 'invoice_prefix', 'document_language')
            + ['logo_url' => $company->logo_path === null ? null : '/api/v1/settings/logo'];
    }

    private function userPayload(User $user): array
    {
        return $user->only('id', 'name', 'email') + ['roles' => $user->getRoleNames()->values()];
    }
}
