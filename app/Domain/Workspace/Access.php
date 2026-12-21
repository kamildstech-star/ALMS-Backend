<?php

namespace App\Domain\Workspace;

use App\Models\Company;
use App\Models\User;
use Closure;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

final class Access
{
    public const READ = 'workspace.read';

    public const DRAFT = 'records.draft';

    public const POST = 'records.post';

    public const REVERSE = 'records.reverse';

    public const EXPORT = 'reports.export';

    public const USERS = 'users.manage';

    public const SETTINGS = 'settings.manage';

    public const USER_ROLES = ['admin', 'accountant', 'staff', 'viewer'];

    public static function inCompany(Company $company, Closure $operation): mixed
    {
        $previous = getPermissionsTeamId();
        setPermissionsTeamId($company->getKey());

        try {
            return $operation();
        } finally {
            setPermissionsTeamId($previous);
        }
    }

    public static function seedRoles(): void
    {
        $matrix = [
            'owner' => [self::READ, self::DRAFT, self::POST, self::REVERSE, self::EXPORT, self::USERS, self::SETTINGS],
            'admin' => [self::READ, self::DRAFT, self::POST, self::REVERSE, self::EXPORT, self::USERS, self::SETTINGS],
            'accountant' => [self::READ, self::DRAFT, self::POST, self::REVERSE, self::EXPORT],
            'staff' => [self::READ, self::DRAFT],
            'viewer' => [self::READ],
        ];
        foreach ($matrix['owner'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        foreach ($matrix as $name => $permissions) {
            Role::findOrCreate($name, 'web')->syncPermissions($permissions);
        }
    }

    public static function clearRoleRelations(User $user): void
    {
        $user->unsetRelation('roles')->unsetRelation('permissions');
    }
}
