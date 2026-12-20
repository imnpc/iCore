<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * 用户数据填充器。
 */
class UserSeeder extends Seeder
{
    /**
     * 执行用户数据填充。
     */
    public function run(): void
    {
        // 生产环境不填充演示用户，避免固定弱密码账号被登录利用。
        if (app()->environment('production')) {
            return;
        }

        $faker = fake('zh_CN');
        // 未配置种子密码时生成随机密码，不再使用任何人可知的固定密码。
        $seedPassword = (string) (env('SEED_USER_PASSWORD') ?: '');
        $password = Hash::make($seedPassword !== '' ? $seedPassword : Str::random(32));

        $users = new Collection;
        for ($index = 0; $index < 20; $index++) {
            $users->push(User::query()->create([
                'name' => $faker->name(),
                'email' => $faker->unique()->safeEmail(),
                'mobile' => $faker->unique()->numerify('1##########'),
                'status' => $faker->boolean() ? 1 : 0,
                'parent_id' => 0,
                'avatar' => null,
                'email_verified_at' => now(),
                'password' => $password,
                'remember_token' => $faker->regexify('[A-Za-z0-9]{10}'),
            ]));
        }

        $userIds = $users->pluck('id')->all();
        foreach ($users as $user) {
            if ($faker->boolean(35)) {
                $availableParentIds = array_values(array_filter(
                    $userIds,
                    static fn (int $candidateId): bool => $candidateId !== $user->id
                ));

                if ($availableParentIds !== []) {
                    $user->forceFill([
                        'parent_id' => $faker->randomElement($availableParentIds),
                    ])->save();
                }
            }
        }
    }
}
