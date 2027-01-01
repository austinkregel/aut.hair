<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Marks a user's email address as verified without the emailed link, for installs that
 * can't send mail. Nothing here proves who owns the address: whoever runs it vouches
 * for that, and protected apps will then sign the user in as that address.
 */
class VerifyUser extends Command
{
    protected $signature = 'user:verify {email : The address the user has now}';

    protected $description = "Mark a user's email address as verified, once you know it is really theirs";

    public function handle(): int
    {
        $email = $this->argument('email');
        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No user has the email address {$email}.");

            return Command::FAILURE;
        }

        if ($user->hasVerifiedEmail()) {
            $this->info("{$user->email} is already verified.");

            return Command::SUCCESS;
        }

        $user->markEmailAsVerified();

        $this->info("Verified {$user->email} ({$user->name}).");

        return Command::SUCCESS;
    }
}
