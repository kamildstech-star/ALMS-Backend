<?php

namespace App\Console\Commands;

use App\Domain\Workspace\Access;
use App\Domain\Workspace\Audit;
use App\Models\Company;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CreateWorkspace extends Command
{
    protected $signature = 'alms:workspace:create';

    protected $description = 'Create a company and its first owner interactively';

    public function handle(): int
    {
        $data = [
            'company' => $this->ask('Company name'),
            'name' => $this->ask('Owner name'),
            'email' => mb_strtolower(trim((string) $this->ask('Owner email'))),
            'password' => $this->secret('Owner password (at least 12 characters)'),
            'password_confirmation' => $this->secret('Confirm owner password'),
        ];
        $validator = Validator::make($data, [
            'company' => ['required', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:254', 'unique:users,email'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($validator): void {
            $data = $validator->validated();
            $company = Company::create(['display_name' => $data['company']]);
            $owner = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            $company->users()->attach($owner);
            Access::inCompany($company, function () use ($owner): void {
                Access::seedRoles();
                $owner->assignRole('owner');
            });
            Audit::record('workspace.created', $owner, $company);
        });
        $this->info('Workspace and owner created.');

        return self::SUCCESS;
    }
}
