<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Jobs\ProcessShopifyWebhookEvent;
use App\Models\CarrierClaim;
use App\Models\CarrierClaimPayment;
use App\Models\CarrierClaimPolicy;
use App\Models\HealthIncident;
use App\Models\InboundStock;
use App\Models\IssueEntry;
use App\Models\IssueWorkflowRule;
use App\Models\McpConnection;
use App\Models\OperationalField;
use App\Models\OperationalIssue;
use App\Models\PackagingEntry;
use App\Models\PackagingMaterial;
use App\Models\PackingSession;
use App\Models\PickListSnapshot;
use App\Models\PickListTemplate;
use App\Models\ReplenishmentItem;
use App\Models\ReportSchedule;
use App\Models\ShippingBillingEntry;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Notifications\IssueAttention;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Local-only fixture data for the Playwright E2E suite (tests/e2e). Creates the same store and
 * users as the dev-login shortcut, plus one or more records behind every detail page, so the
 * browser crawl reaches show/edit screens. Never run against real data.
 */
class E2eSeeder extends Seeder
{
    public function run(): void
    {
        abort_if(app()->environment('production'), 403, 'The E2E seeder never runs in production.');

        $store = Store::firstOrCreate(
            ['slug' => 'dev-store'],
            ['label' => 'Dev Store', 'shopify_store' => 'dev-store', 'shopify_access_token' => 'dev-token'],
        );
        $admin = $this->devUser('admin', $store);
        $operator = $this->devUser('operator', $store);
        $owned = ['store_id' => $store->id];

        $issues = OperationalIssue::factory()->count(4)->sequence(
            ['title' => 'Missing order #5001', 'reference' => '#5001', 'priority' => 'high', 'owner_user_id' => $operator->id],
            ['title' => 'Address check failed #5002', 'reference' => '#5002', 'status' => 'in_progress'],
            ['title' => 'Voided label #5003', 'reference' => '#5003', 'status' => 'resolved', 'resolved_at' => now()],
            ['title' => 'Stalled shipment #5004', 'reference' => '#5004', 'source_tool' => 'shipment_movement'],
        )->create($owned);
        IssueEntry::factory()->create(['operational_issue_id' => $issues->first()->id, 'body' => 'Checked with the warehouse.']);
        IssueWorkflowRule::factory()->create([...$owned, 'escalation_user_id' => $admin->id]);

        $claim = CarrierClaim::factory()->create($owned);
        CarrierClaimPayment::factory()->create(['carrier_claim_id' => $claim->id]);
        CarrierClaimPolicy::factory()->create($owned);

        $material = PackagingMaterial::factory()->create([...$owned, 'name' => 'Seeded mailer', 'name_key' => PackagingMaterial::nameKey('Seeded mailer'), 'low_stock_threshold' => 20]);
        PackagingEntry::factory()->create(['packaging_material_id' => $material->id]);

        PackingSession::factory()->create([...$owned, 'created_by' => $operator->id, 'order_number' => '#5101']);
        PickListTemplate::factory()->create([...$owned, 'name' => 'Seeded template']);
        PickListSnapshot::factory()->create([...$owned, 'created_by' => $operator->id]);

        ReportSchedule::factory()->create([...$owned, 'user_id' => $admin->id]);
        $supplier = Supplier::factory()->create([...$owned, 'name' => 'Seeded supplier', 'name_key' => Supplier::nameKey('Seeded supplier')]);
        ReplenishmentItem::factory()->create([...$owned, 'supplier_id' => $supplier->id, 'sku' => 'SEED-SKU']);
        InboundStock::factory()->create([...$owned, 'sku' => 'SEED-SKU']);
        OperationalField::factory()->create($owned);
        McpConnection::factory()->create([...$owned, 'user_id' => $operator->id]);
        WebhookEvent::factory()->create([...$owned, 'shop_domain' => 'dev-store.myshopify.com', 'status' => 'failed']);
        ShippingBillingEntry::factory()->create([...$owned, 'account_fingerprint' => ShippingBillingEntry::accountFingerprint($store), 'posted_at' => now()->subDays(2)->toDateString()]);
        HealthIncident::factory()->create();
        foreach (['E2E retry job', 'E2E forget job'] as $displayName) {
            $uuid = (string) Str::uuid();
            $command = serialize(new ProcessShopifyWebhookEvent(PHP_INT_MAX));
            DB::table('failed_jobs')->insert(['uuid' => $uuid, 'connection' => 'sync', 'queue' => 'default', 'exception' => 'RuntimeException: seeded failure', 'failed_at' => now(), 'payload' => json_encode([
                'uuid' => $uuid, 'displayName' => $displayName, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'maxTries' => null, 'maxExceptions' => null,
                'failOnTimeout' => false, 'backoff' => null, 'timeout' => null, 'retryUntil' => null, 'data' => ['commandName' => ProcessShopifyWebhookEvent::class, 'command' => $command],
            ], JSON_THROW_ON_ERROR)]);
        }
        $store->ignoredOrders()->create(['order_number' => '5201', 'reason' => 'Seeded duplicate', 'ignored_at' => now()->toDateString()]);
        $admin->notify(new IssueAttention($issues->last(), 'Escalated'));
        foreach ([2, 1] as $daysAgo) {
            $date = now()->subDays($daysAgo)->toDateString();
            $store->auditSnapshots()->create(['tool' => 'run_audit', 'report_date' => $date, 'start_date' => $date, 'end_date' => $date, 'rows_found' => 2, 'result' => ['missing' => [['name' => '5301'], ['name' => '5302']]]]);
        }
    }

    private function devUser(string $role, Store $store): User
    {
        $user = User::firstOrCreate(
            ['email' => "dev-{$role}@local.test"],
            ['name' => ucfirst($role).' (Dev)', 'password' => Hash::make('password'), 'role' => UserRole::from($role)],
        );
        $user->stores()->syncWithoutDetaching([$store->id]);

        return $user;
    }
}
