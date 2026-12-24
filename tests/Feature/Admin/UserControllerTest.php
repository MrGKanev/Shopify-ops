<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Http\Requests\UserUpdateRequest;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    public function test_user_email_with_array_value_fails_validation(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $input = ['name' => 'Example', 'email' => ['bad'], 'role' => UserRole::Admin->value, 'store_ids' => [$store->id], 'password' => 'secure-password', 'password_confirmation' => 'secure-password'];

        $this->actingAs($admin)->post(route('admin.users.store'), $input)->assertSessionHasErrors('email');
        $this->actingAs($admin)->put(route('admin.users.update', $admin), $input)->assertSessionHasErrors('email');
        $this->assertSame(1, User::query()->count());
    }

    public function test_administrator_can_render_user_forms_without_exposing_passwords(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $user = User::factory()->create(['password' => 'hidden-password']);
        $user->stores()->attach($store);

        $this->actingAs($admin)
            ->get(route('admin.users.create'))
            ->assertOk()
            ->assertSeeText('Add user');

        $this->actingAs($admin)
            ->get(route('admin.users.edit', $user))
            ->assertOk()
            ->assertSeeText('Edit '.$user->name)
            ->assertDontSee('hidden-password');
    }

    public function test_bulgarian_user_form_posts_raw_role_values_that_pass_validation(): void
    {
        app()->setLocale('bg');
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $user = User::factory()->create();
        $user->stores()->attach($store);

        $form = $this->actingAs($admin)->get(route('admin.users.create'))->assertOk();
        foreach (UserRole::cases() as $role) {
            $form->assertSee('<option value="'.$role->value.'"', false)
                ->assertSeeText(__($role->value));
        }
        $form->assertDontSee('<option value="'.__(UserRole::Operator->value).'"', false);

        $this->actingAs($admin)->get(route('admin.users.edit', $user))
            ->assertOk()
            ->assertSee('<option value="'.UserRole::Viewer->value.'"', false);

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Оператор',
            'email' => 'bg-operator@example.com',
            'password' => 'secure-password',
            'password_confirmation' => 'secure-password',
            'role' => UserRole::Operator->value,
            'store_ids' => [$store->getKey()],
        ])->assertSessionHasNoErrors();
        $this->assertSame(UserRole::Operator, User::query()->where('email', 'bg-operator@example.com')->firstOrFail()->role);

        $this->actingAs($admin)->put(route('admin.users.update', $user), [
            'name' => $user->name,
            'email' => $user->email,
            'role' => UserRole::Admin->value,
            'store_ids' => [$store->getKey()],
        ])->assertSessionHasNoErrors();
        $this->assertSame(UserRole::Admin, $user->fresh()->role);
    }

    public function test_administrator_can_render_the_user_list_with_escaped_content(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $user = User::factory()->create(['name' => '<script>alert("user")</script>']);
        $user->stores()->attach($store);

        $response = $this->actingAs($admin)->get(route('admin.users.index'));

        $response
            ->assertOk()
            ->assertSee($user->name)
            ->assertDontSee($user->name, false);
    }

    public function test_administrator_can_create_a_user_with_store_access(): void
    {
        $admin = User::factory()->admin()->create();
        $firstStore = Store::factory()->create();
        $secondStore = Store::factory()->create();
        $admin->stores()->attach($firstStore);

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Operations User',
            'email' => ' OPERATOR@EXAMPLE.COM ',
            'password' => 'secure-password',
            'password_confirmation' => 'secure-password',
            'role' => UserRole::Operator->value,
            'store_ids' => [$firstStore->getKey(), $secondStore->getKey()],
            'unexpected' => 'must-not-be-saved',
        ]);

        $user = User::query()->where('email', 'operator@example.com')->firstOrFail();
        $response
            ->assertRedirect(route('admin.users.edit', $user))
            ->assertSessionHas('status', 'User created.');
        $this->assertSame(UserRole::Operator, $user->role);
        $this->assertTrue(Hash::check('secure-password', $user->password));
        $this->assertSame(
            [$firstStore->getKey(), $secondStore->getKey()],
            $user->stores()->orderBy('stores.id')->pluck('stores.id')->all(),
        );
        $this->assertArrayNotHasKey('unexpected', $user->getAttributes());
    }

    public function test_user_creation_rejects_invalid_role_password_and_store_access(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);

        $response = $this->from(route('admin.users.create'))
            ->actingAs($admin)
            ->post(route('admin.users.store'), [
                'name' => 'Invalid User',
                'email' => 'invalid@example.com',
                'password' => 'short',
                'password_confirmation' => 'different',
                'role' => 'owner',
                'store_ids' => [999999],
            ]);

        $response
            ->assertRedirect(route('admin.users.create'))
            ->assertSessionHasErrors(['password', 'role', 'store_ids.0']);
        $this->assertDatabaseMissing('users', ['email' => 'invalid@example.com']);
    }

    public function test_user_creation_rejects_a_duplicate_email(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        User::factory()->create(['email' => 'existing@example.com']);

        $response = $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Duplicate User',
            'email' => 'EXISTING@EXAMPLE.COM',
            'password' => 'secure-password',
            'password_confirmation' => 'secure-password',
            'role' => UserRole::Viewer->value,
            'store_ids' => [$store->getKey()],
        ]);

        $response->assertSessionHasErrors([
            'email' => 'The email has already been taken.',
        ]);
        $this->assertSame(2, User::query()->count());
    }

    public function test_user_update_keeps_blank_password_and_replaces_store_access(): void
    {
        $admin = User::factory()->admin()->create();
        $firstStore = Store::factory()->create();
        $secondStore = Store::factory()->create();
        $admin->stores()->attach($firstStore);
        $user = User::factory()->create(['password' => 'original-password']);
        $user->stores()->attach($firstStore);
        $originalPassword = $user->password;

        $response = $this->actingAs($admin)->put(route('admin.users.update', $user), [
            'name' => 'Updated User',
            'email' => 'updated@example.com',
            'password' => '',
            'password_confirmation' => '',
            'role' => UserRole::Viewer->value,
            'store_ids' => [$secondStore->getKey()],
        ]);

        $response
            ->assertRedirect()
            ->assertSessionHas('status', 'User updated.');
        $user->refresh();
        $this->assertSame('Updated User', $user->name);
        $this->assertSame($originalPassword, $user->password);
        $this->assertSame([$secondStore->getKey()], $user->stores()->pluck('stores.id')->all());
    }

    public function test_final_administrator_cannot_be_demoted(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);

        $response = $this->from(route('admin.users.edit', $admin))
            ->actingAs($admin)
            ->put(route('admin.users.update', $admin), [
                'name' => $admin->name,
                'email' => $admin->email,
                'role' => UserRole::Operator->value,
                'store_ids' => [$store->getKey()],
            ]);

        $response
            ->assertRedirect(route('admin.users.edit', $admin))
            ->assertSessionHasErrors([
                'role' => 'The final administrator cannot be demoted.',
            ]);
        $this->assertSame(UserRole::Admin, $admin->fresh()->role);
    }

    public function test_administrator_can_be_demoted_when_another_administrator_exists(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);

        $response = $this->actingAs($admin)->put(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => UserRole::Operator->value,
            'store_ids' => [$store->getKey()],
        ]);

        $response->assertRedirect();
        $this->assertSame(UserRole::Operator, $admin->fresh()->role);
    }

    public function test_user_changes_require_a_recent_password_confirmation(): void
    {
        $this->flushSession();
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $user = User::factory()->create(['role' => UserRole::Operator]);
        $input = ['name' => 'Example', 'email' => 'new-admin@example.com', 'role' => UserRole::Admin->value, 'store_ids' => [$store->id], 'password' => 'secure-password', 'password_confirmation' => 'secure-password'];

        $this->actingAs($admin)->from(route('admin.users.edit', $user))->put(route('admin.users.update', $user), $input)
            ->assertRedirect(route('password.confirm'));
        $this->assertSame(route('admin.users.edit', $user), session('url.intended'));
        $this->actingAs($admin)->post(route('admin.users.store'), $input)->assertRedirect(route('password.confirm'));

        $this->assertSame(UserRole::Operator, $user->fresh()->role);
        $this->assertDatabaseMissing('users', ['email' => 'new-admin@example.com']);
    }

    public function test_final_administrator_check_is_repeated_inside_the_update_transaction(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $this->app->afterResolving(UserUpdateRequest::class, function () use ($otherAdmin): void {
            $otherAdmin->update(['role' => UserRole::Operator]);
        });

        $this->actingAs($admin)->from(route('admin.users.edit', $admin))->put(route('admin.users.update', $admin), [
            'name' => $admin->name,
            'email' => $admin->email,
            'role' => UserRole::Operator->value,
            'store_ids' => [$store->getKey()],
        ])->assertRedirect(route('admin.users.edit', $admin))->assertSessionHasErrors(['role' => 'The final administrator cannot be demoted.']);

        $this->assertSame(UserRole::Admin, $admin->fresh()->role);
    }
}
