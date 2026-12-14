<?php

namespace Database\Seeders;

use App\Credits\Credits;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Config;
use RuntimeException;

final class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seeds only the demo user and its starting credit: its generations are created through the app, so they are real
     * Pixelforge generations and our costs still match GET /v1/usage. It is also the operator reviewers open the admin
     * report with; is_operator is not fillable, so it is set on its own.
     */
    public function run(): void
    {
        $password = Config::string('app.demo_user.password');

        if ($password === '') {
            throw new RuntimeException('Set DEMO_USER_PASSWORD before seeding the demo user.');
        }

        $demo = User::query()->updateOrCreate(
            ['email' => Config::string('app.demo_user.email')],
            ['name' => 'Demo reviewer', 'password' => $password],
        );

        $demo->is_operator = true;
        $demo->save();

        // Once only, so seeding again never tops the shared account up.
        app(Credits::class)->grantWelcome($demo);
    }
}
