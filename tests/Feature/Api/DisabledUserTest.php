<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DisabledUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_disabled_user_cannot_login(): void
    {
        $user = User::factory()->disabled()->create([
            'password' => Hash::make('password'),
        ]);

        $this->mock('captcha', function ($mock): void {
            $mock->shouldReceive('check_api')->once()->andReturnTrue();
        });

        $this->postJson('/api/v1/user/login', [
            'email' => $user->email,
            'password' => 'password',
            'captcha_key' => 'captcha-key',
            'captcha' => 'captcha',
        ])->assertForbidden();

        $this->assertFalse(Auth::guard('web')->check());
    }

    public function test_disabled_user_cannot_access_api_with_existing_token(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $user->forceFill(['status' => 0])->save();

        $this->getJson('/api/v1/user/me')
            ->assertForbidden();
    }
}
