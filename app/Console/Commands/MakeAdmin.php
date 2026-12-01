<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class MakeAdmin extends Command
{
    protected $signature = 'admin:make {email : Email of an existing account} {--revoke : Set the account back to member}';

    protected $description = 'Give an existing account the admin role (or take it away with --revoke)';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('No account with that email. Register it first, then run this again.');

            return self::FAILURE;
        }

        $role = $this->option('revoke') ? 'member' : 'admin';
        $user->forceFill(['role' => $role])->save();

        $this->info("{$user->email} is now: {$role}");

        return self::SUCCESS;
    }
}
