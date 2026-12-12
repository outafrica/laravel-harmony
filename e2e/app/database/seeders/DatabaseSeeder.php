<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['amina', 'brian'] as $name) {
            User::create(['name' => $name, 'email' => "{$name}@example.test", 'password' => "password-{$name}"]);
        }
    }
}
