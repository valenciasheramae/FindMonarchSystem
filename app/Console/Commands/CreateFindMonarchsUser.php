<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Creates a FindMonarchs Administrator or Map Editor account without hardcoded default credentials.
 */
class CreateFindMonarchsUser extends Command
{
    protected $signature = 'findmonarchs:create-user
        {--name= : Full name of the staff user}
        {--email= : Unique email address}
        {--role= : User role (admin or map_editor)}
        {--password= : Plaintext password (prompted securely if omitted)}';

    protected $description = 'Create an active Administrator or Map Editor account for FindMonarchs';

    public function handle(): int
    {
        $name = (string) ($this->option('name') ?: $this->ask('Full name'));
        $email = (string) ($this->option('email') ?: $this->ask('Email address'));
        $roleInput = (string) ($this->option('role') ?: $this->choice(
            'Role',
            [UserRole::Admin->value, UserRole::MapEditor->value],
            UserRole::MapEditor->value,
        ));

        $role = UserRole::tryFrom($roleInput);
        if (! $role) {
            $this->error("Invalid role '{$roleInput}'. Allowed values: admin, map_editor.");

            return self::FAILURE;
        }

        if ($name === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Valid name and email address are required.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->error("A user with email '{$email}' already exists.");

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: $this->secret('Password (minimum 8 characters)'));
        if (strlen($password) < 8) {
            $this->error('Password must be at least 8 characters.');

            return self::FAILURE;
        }

        $user = User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => $role,
            'is_active' => true,
        ]);

        $this->info("Created {$user->role->label()} account: {$user->email} (ID {$user->id}).");

        return self::SUCCESS;
    }
}
