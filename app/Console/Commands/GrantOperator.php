<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** The only way, besides the demo seeder, to make a user an operator: no request can set is_operator. */
#[Signature('operator:grant {email : The user\'s email} {--revoke : Take operator access away instead}')]
#[Description('Let a user open the admin report, or stop them with --revoke')]
final class GrantOperator extends Command
{
    public function handle(): int
    {
        /** @var string $email */
        $email = $this->argument('email');
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No user has the email {$email}.");

            return self::FAILURE;
        }

        $user->is_operator = $this->option('revoke') !== true;
        $user->save();

        $this->info($user->is_operator
            ? "{$user->name} (#{$user->id}) can now open the admin report."
            : "{$user->name} (#{$user->id}) can no longer open the admin report.");

        return self::SUCCESS;
    }
}
