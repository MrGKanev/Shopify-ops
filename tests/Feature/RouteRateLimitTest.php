<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class RouteRateLimitTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_password_confirmation_is_not_blocked_by_requests_to_other_throttled_routes(): void
    {
        $admin = $this->adminWithStore();

        foreach (range(1, 7) as $attempt) {
            $this->actingAs($admin)->getJson(route('command-palette'))->assertOk();
        }

        $this->actingAs($admin)->post('/user/confirm-password', ['password' => 'password'])
            ->assertRedirect()
            ->assertSessionHas('auth.password_confirmed_at');
    }

    public function test_password_confirmation_returns_429_after_six_attempts_a_minute(): void
    {
        $admin = $this->adminWithStore();

        foreach (range(1, 6) as $attempt) {
            $this->actingAs($admin)->post('/user/confirm-password', ['password' => 'wrong-password']);
        }

        $this->actingAs($admin)->post('/user/confirm-password', ['password' => 'password'])->assertTooManyRequests();
    }

    public function test_command_palette_returns_429_after_120_requests_a_minute(): void
    {
        $admin = $this->adminWithStore();

        foreach (range(1, 120) as $attempt) {
            $this->actingAs($admin)->getJson(route('command-palette'));
        }

        $this->actingAs($admin)->getJson(route('command-palette'))->assertTooManyRequests();
    }

    private function adminWithStore(): User
    {
        $admin = User::factory()->admin()->create();
        $admin->stores()->attach(Store::factory()->create());

        return $admin;
    }
}
