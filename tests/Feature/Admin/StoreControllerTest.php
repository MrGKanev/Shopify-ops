<?php

namespace Tests\Feature\Admin;

use App\Models\Store;
use App\Models\StoreSettings\OperationalDigestPolicy;
use App\Models\StoreSettings\ReturnExceptionPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class StoreControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_store_validation_does_not_flash_integration_secrets(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $input = [
            'slug' => 'example',
            'label' => '',
            'shopify_store' => 'example',
            'shopify_access_token' => 'private-token',
            'shopify_client_id' => 'client-id',
            'shopify_client_secret' => 'client-secret',
            'shopify_webhook_secret' => 'webhook-secret',
            'shipstation_api_key' => 'api-key',
            'shipstation_api_secret' => 'api-secret',
            'shipstation_v2_api_key' => 'v2-api-key',
            'delivery_watch_days' => 5,
        ];

        foreach (['create', 'update'] as $action) {
            $response = $action === 'create'
                ? $this->actingAs($admin)->post(route('admin.stores.store'), $input)
                : $this->actingAs($admin)->put(route('admin.stores.update', $store), $input);
            $response->assertSessionHasErrors('label');
            foreach (['shopify_access_token', 'shopify_client_secret', 'shopify_webhook_secret', 'shipstation_api_key', 'shipstation_api_secret', 'shipstation_v2_api_key'] as $field) {
                $response->assertSessionMissing('_old_input.'.$field);
            }
        }
    }

    public function test_store_identifiers_with_array_values_fail_validation(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);
        $input = ['slug' => ['bad'], 'shopify_store' => ['bad'], 'label' => 'Store', 'delivery_watch_days' => 5];

        $this->actingAs($admin)->post(route('admin.stores.store'), $input)->assertSessionHasErrors(['slug', 'shopify_store']);
        $this->actingAs($admin)->put(route('admin.stores.update', $store), $input)->assertSessionHasErrors(['slug', 'shopify_store']);
        $this->assertSame(1, Store::query()->count());
    }

    public function test_administrator_can_render_store_forms_without_exposing_credentials(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create([
            'shopify_access_token' => 'hidden-token',
            'shipstation_api_key' => 'hidden-key',
        ]);
        $admin->stores()->attach($store);

        $this->actingAs($admin)
            ->get(route('admin.stores.create'))
            ->assertOk()
            ->assertSeeText('Add store');

        $this->actingAs($admin)
            ->get(route('admin.stores.edit', $store))
            ->assertOk()
            ->assertSeeText('Edit '.$store->label)
            ->assertDontSee('hidden-token')
            ->assertDontSee('hidden-key');
    }

    public function test_administrator_can_render_the_store_list_without_exposing_credentials(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create([
            'label' => '<script>alert("store")</script>',
            'shopify_access_token' => 'hidden-token',
        ]);
        $admin->stores()->attach($store);

        $response = $this->actingAs($admin)->get(route('admin.stores.index'));

        $response
            ->assertOk()
            ->assertSee($store->label)
            ->assertDontSee($store->label, false)
            ->assertDontSee('hidden-token');
    }

    public function test_administrator_can_create_a_normalized_store_and_receives_access(): void
    {
        $admin = User::factory()->admin()->create();
        $currentStore = Store::factory()->create();
        $admin->stores()->attach($currentStore);

        $response = $this->actingAs($admin)->post(route('admin.stores.store'), [
            'slug' => ' New-Store ',
            'label' => 'New Store',
            'shopify_store' => 'New-Shop.myshopify.com',
            'shopify_access_token' => 'shopify-token',
            'shipstation_api_key' => 'shipstation-key',
            'shipstation_api_secret' => 'shipstation-secret',
            'store_number' => '10001',
            'delivery_watch_days' => 9,
            'unexpected' => 'must-not-be-saved',
        ]);

        $store = Store::query()->where('slug', 'new-store')->firstOrFail();
        $response
            ->assertRedirect(route('admin.stores.edit', $store))
            ->assertSessionHas('status', 'Store created.');
        $this->assertSame('new-shop', $store->shopify_store);
        $this->assertSame('shopify-token', $store->shopify_access_token);
        $this->assertSame(9, $store->delivery_watch_days);
        $this->assertTrue($admin->stores()->whereKey($store)->exists());
        $this->assertArrayNotHasKey('unexpected', $store->getAttributes());
    }

    public function test_store_creation_rejects_missing_and_invalid_values(): void
    {
        $admin = User::factory()->admin()->create();
        $currentStore = Store::factory()->create();
        $admin->stores()->attach($currentStore);

        $response = $this->from(route('admin.stores.create'))
            ->actingAs($admin)
            ->post(route('admin.stores.store'), [
                'slug' => 'invalid slug',
                'shopify_store' => 'invalid domain.example.com',
            ]);

        $response
            ->assertRedirect(route('admin.stores.create'))
            ->assertSessionHasErrors([
                'slug' => 'The slug field must only contain letters, numbers, dashes, and underscores.',
                'label' => 'The label field is required.',
                'shopify_store' => 'The shopify store field must only contain letters, numbers, dashes, and underscores.',
                'shopify_access_token' => 'The shopify access token field is required when shopify client id is not present.',
            ]);
        $this->assertSame(1, Store::query()->count());
    }

    public function test_store_creation_rejects_duplicate_identifiers(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create([
            'slug' => 'existing-store',
            'shopify_store' => 'existing-shop',
        ]);
        $admin->stores()->attach($store);

        $response = $this->actingAs($admin)->post(route('admin.stores.store'), [
            'slug' => 'existing-store',
            'label' => 'Duplicate Store',
            'shopify_store' => 'existing-shop.myshopify.com',
            'shopify_access_token' => 'shopify-token',
        ]);

        $response->assertSessionHasErrors([
            'slug' => 'The slug has already been taken.',
            'shopify_store' => 'The shopify store has already been taken.',
        ]);
        $this->assertSame(1, Store::query()->count());
    }

    public function test_store_update_keeps_blank_credentials_and_can_replace_selected_credentials(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create([
            'shopify_access_token' => 'original-shopify-token',
            'shipstation_api_key' => 'original-key',
            'shipstation_api_secret' => 'original-secret',
        ]);
        $admin->stores()->attach($store);

        $response = $this->actingAs($admin)->put(route('admin.stores.update', $store), [
            'slug' => $store->slug,
            'label' => 'Renamed Store',
            'shopify_store' => $store->shopify_store,
            'shopify_access_token' => '',
            'shipstation_api_key' => 'replacement-key',
            'shipstation_api_secret' => '',
            'store_number' => '',
            'delivery_watch_days' => 12,
        ]);

        $response
            ->assertRedirect()
            ->assertSessionHas('status', 'Store updated.');
        $store->refresh();
        $this->assertSame('Renamed Store', $store->label);
        $this->assertSame('original-shopify-token', $store->shopify_access_token);
        $this->assertSame('replacement-key', $store->shipstation_api_key);
        $this->assertSame('original-secret', $store->shipstation_api_secret);
        $this->assertNull($store->store_number);
        $this->assertSame(12, $store->delivery_watch_days);
    }

    public function test_store_settings_render_the_subscription_removal_retry_action(): void
    {
        $store = Store::factory()->create();
        $store->forceFill(['shipstation_monitoring_enabled' => false, 'shipstation_monitoring_token' => 'private-token', 'shipstation_monitoring_status' => 'failed'])->save();
        $admin = User::factory()->admin()->create();
        $admin->stores()->attach($store);

        $this->actingAs($admin)->get(route('admin.stores.edit', $store))->assertOk()->assertSeeText('Retry subscription removal')->assertDontSee('private-token');
    }

    public function test_store_forms_prefill_digest_and_return_deadlines_from_the_policy_defaults_or_stored_values(): void
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create(['operational_digest_policy' => ['sla_days' => 9, 'lookback_days' => 'bad'], 'return_exception_policy' => ['approval_days' => 4]]);
        $admin->stores()->attach($store);

        $create = $this->actingAs($admin)->get(route('admin.stores.create'))->assertOk();
        $edit = $this->actingAs($admin)->get(route('admin.stores.edit', $store))->assertOk();

        $digest = new OperationalDigestPolicy;
        $returns = new ReturnExceptionPolicy;
        foreach (['sla_days' => $digest->slaDays, 'lookback_days' => $digest->lookbackDays] as $key => $days) {
            $create->assertSee('name="operational_digest_policy['.$key.']" type="number" min="1" max="365" required value="'.$days.'"', false);
        }
        foreach (['approval_days' => $returns->approvalDays, 'processing_days' => $returns->processingDays, 'exchange_days' => $returns->exchangeDays] as $key => $days) {
            $create->assertSee('name="return_exception_policy['.$key.']" type="number" min="1" max="90" required value="'.$days.'"', false);
        }
        $edit->assertSee('name="operational_digest_policy[sla_days]" type="number" min="1" max="365" required value="9"', false);
        $edit->assertSee('name="operational_digest_policy[lookback_days]" type="number" min="1" max="365" required value="'.$digest->lookbackDays.'"', false);
        $edit->assertSee('name="return_exception_policy[approval_days]" type="number" min="1" max="90" required value="4"', false);
        $edit->assertSee('name="return_exception_policy[exchange_days]" type="number" min="1" max="90" required value="'.$returns->exchangeDays.'"', false);
    }
}
