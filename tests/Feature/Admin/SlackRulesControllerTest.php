<?php

namespace Tests\Feature\Admin;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SlackRulesControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith(['audit_min_missing', -1, 'The audit min missing field must be at least 0.'])]
    #[TestWith(['audit_min_missing', 100001, 'The audit min missing field must not be greater than 100000.'])]
    #[TestWith(['audit_min_missing', 1.5, 'The audit min missing field must be an integer.'])]
    #[TestWith(['scan_min_rows', 0, 'The scan min rows field must be at least 1.'])]
    #[TestWith(['scan_min_rows', 100001, 'The scan min rows field must not be greater than 100000.'])]
    #[TestWith(['scan_min_rows', 1.5, 'The scan min rows field must be an integer.'])]
    public function test_invalid_thresholds_preserve_slack_rules(string $field, mixed $value, string $message): void
    {
        [$admin, $store] = $this->makeUserAndStore(true);
        $original = $store->slack_rules->toArray();
        $input = ['audit_min_missing' => 0, 'scan_min_rows' => 1];

        $this->actingAs($admin)->put('/admin/slack-rules', [...$input, $field => $value])
            ->assertSessionHasErrors([$field => $message]);

        $this->assertSame($original, $store->fresh()->slack_rules->toArray());
    }

    public function test_array_mentions_are_rejected_without_replacing_saved_rules(): void
    {
        [$admin, $store] = $this->makeUserAndStore(true);
        $original = $store->slack_rules->toArray();

        $this->actingAs($admin)->put('/admin/slack-rules', ['audit_min_missing' => 0, 'scan_min_rows' => 1, 'mentions' => ['invalid']])->assertSessionHasErrors('mentions');

        $this->assertSame($original, $store->fresh()->slack_rules->toArray());
    }

    public function test_only_admin_can_view_and_save_normalized_store_rules(): void
    {
        $this->get('/admin/slack-rules')->assertRedirect(route('login'));
        [$operator] = $this->makeUserAndStore(false);
        $this->actingAs($operator)->get('/admin/slack-rules')->assertForbidden();
        [$admin, $store] = $this->makeUserAndStore(true);
        $this->actingAs($admin)->get('/admin/slack-rules')->assertOk()->assertSeeText('Slack webhook is not configured');
        $this->actingAs($admin)->put('/admin/slack-rules', ['audit_enabled' => '1', 'audit_min_missing' => 2, 'scan_enabled' => '1', 'scan_min_rows' => 5, 'mentions' => 'jane@example.com, u012abc3de U012ABC3DE S024XYZ9FG'])->assertRedirect()->assertSessionHas('status');
        $this->assertSame(['audit_enabled' => true, 'audit_min_missing' => 2, 'include_zero_audit' => false, 'scan_enabled' => true, 'scan_min_rows' => 5, 'mentions' => 'U012ABC3DE S024XYZ9FG'], $store->fresh()->slack_rules->toArray());
        $this->actingAs($admin)->put('/admin/slack-rules', ['audit_min_missing' => -1])->assertSessionHasErrors('audit_min_missing');
    }

    private function makeUserAndStore(bool $admin): array
    {
        $user = $admin ? User::factory()->admin()->create() : User::factory()->operator()->create();
        $store = Store::factory()->create();
        $user->stores()->attach($store);

        return [$user, $store];
    }
}
