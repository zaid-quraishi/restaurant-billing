<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * First-run setup: names the restaurant and creates its owner. The owner then signs
 * in and finishes menu, logo, business details and staff in the /welcome wizard.
 */
class CreateOwner extends Command
{
    protected $signature = 'app:create-owner
        {email : Owner sign-in email}
        {--name=Owner : Owner display name}
        {--restaurant= : Restaurant name shown on bills and the storefront}';

    protected $description = 'Create an owner account (password from OWNER_PASSWORD, or generated and printed once)';

    public function handle(): int
    {
        $configured = (string) config('app.owner_password');
        $password = $configured !== '' ? $configured : Str::password(20, symbols: false);

        $validator = Validator::make(
            ['email' => $this->argument('email'), 'name' => $this->option('name'), 'password' => $password],
            ['email' => 'required|email|max:255|unique:users,email', 'name' => 'required|string|max:255', 'password' => 'min:8'],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        if ($restaurant = $this->option('restaurant')) {
            Setting::current()->update(['upi_name' => $restaurant]);
        }

        User::create([
            'name' => $this->option('name'),
            'email' => $this->argument('email'),
            'password' => $password,
            'role' => 'owner',
        ]);

        $this->info("Owner {$this->argument('email')} created. Sign in at /login.");

        if ($configured === '') {
            $this->warn("Generated password (shown once): {$password}");
        }

        return self::SUCCESS;
    }
}
