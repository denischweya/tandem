<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OAuthIdentity;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OAuthIdentity>
 */
class OAuthIdentityFactory extends Factory
{
    protected $model = OAuthIdentity::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'google',
            'subject' => (string) fake()->unique()->numerify('1####################'),
            'email' => fake()->unique()->safeEmail(),
        ];
    }
}
