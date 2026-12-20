<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_users_do_not_use_fixed_weak_password(): void
    {
        (new UserSeeder)->run();

        $user = User::query()->first();
        $this->assertNotNull($user);
        $this->assertFalse(Hash::check('password', $user->password));
    }
}
