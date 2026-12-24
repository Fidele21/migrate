<?php

namespace Database\Factories;

use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),

            /* An officer who has already enrolled a phone, because that
               is what an officer in this system is: the four inspection
               ranks cannot reach a single screen until they have - see
               App\Http\Middleware\RequireTwoFactor - so a fixture
               without one is not a realistic account, it is an account
               mid-enrolment.
               Sign-in tests, which care about the challenge rather than
               about what lies behind it, opt out with
               withoutAuthenticator() below. */
            ...self::enrolledInTwoFactor(),
        ];
    }

    /**
     * The three columns an enrolled account carries.
     *
     * The secret is a real base32 key rather than a placeholder, so that
     * a test which generates a code from it gets one the server will
     * accept. The recovery codes are real too, for the tests that spend
     * one.
     */
    private static function enrolledInTwoFactor(): array
    {
        $twoFactor = new TwoFactor();

        return [
            'two_factor_secret'         => $twoFactor->newSecret(),
            'two_factor_confirmed_at'   => now(),
            'two_factor_recovery_codes' => $twoFactor->newRecoveryCodes(),
        ];
    }

    /**
     * An account with no authenticator app on it.
     *
     * For the tests that drive the sign-in screens themselves, where an
     * enrolled account would be sent to the code challenge and never
     * reach the thing being tested - and for the tests of enrolment
     * itself, which need an account that has not done it yet.
     */
    public function withoutAuthenticator(): static
    {
        return $this->state(fn (array $attributes) => [
            'two_factor_secret'         => null,
            'two_factor_confirmed_at'   => null,
            'two_factor_recovery_codes' => null,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
