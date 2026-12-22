<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * The way to create an admin: promote a user who registered normally. No admin password exists in
 * any file. (Locally, shoplite:demo also creates a demo admin with a random password.)
 */
class MakeAdmin extends Command
{
    protected $signature = 'shoplite:make-admin {email : Email of a user who has already registered}';

    protected $description = 'Give an existing user the admin role';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();

        if ($user === null) {
            $this->error("No user with the email {$email}. Register that account first, then run this again.");

            return self::FAILURE;
        }

        if ($user->isAdmin()) {
            $this->info("{$email} is already an admin; nothing changed.");

            return self::SUCCESS;
        }

        $user->role = Role::Admin;
        $user->save();
        $this->info("{$email} is now an admin.");

        return self::SUCCESS;
    }
}
