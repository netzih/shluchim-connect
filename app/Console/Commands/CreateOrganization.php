<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('connect:create-organization {name : Organization name} {email : Owner email} {--owner-name= : Owner full name} {--latitude=} {--longitude=} {--timezone=America/Los_Angeles}')]
#[Description('Create an organization and give a user the owner role, creating the user if needed')]
class CreateOrganization extends Command
{
    public function handle(): int
    {
        $organization = Organization::create([
            'name' => $this->argument('name'),
            'timezone' => $this->option('timezone'),
            'latitude' => $this->option('latitude'),
            'longitude' => $this->option('longitude'),
        ]);

        $password = null;
        $user = User::where('email', $this->argument('email'))->first();

        if (! $user) {
            $password = Str::password(16, symbols: false);
            $user = User::create([
                'name' => $this->option('owner-name') ?: $this->argument('email'),
                'email' => $this->argument('email'),
                'password' => $password,
            ]);
        }

        $organization->users()->attach($user, ['role' => 'owner']);

        $this->info("Created {$organization->name} ({$organization->slug}) with owner {$user->email}.");

        if ($password) {
            $this->line("Temporary password: {$password}");
        }

        return self::SUCCESS;
    }
}
