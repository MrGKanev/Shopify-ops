<?php

namespace Tests\Feature\Admin;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmailRulesControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidNotificationInputs')]
    public function test_invalid_notification_rule_preserves_saved_settings(array $input, string $field, string $message): void
    {
        [$admin, $store] = $this->makeUserAndStore();
        $original = $store->fresh()->email_rules->toArray();

        $this->actingAs($admin)->put('/admin/email-rules', $input)->assertSessionHasErrors([$field => $message]);

        $this->assertSame($original, $store->fresh()->email_rules->toArray());
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function invalidNotificationInputs(): array
    {
        $rule = ['mode' => 'immediate', 'threshold' => 1, 'include_zero' => false, 'email' => 'ops@example.com'];

        return [
            'rules required' => [[], 'rules', 'The rules field is required.'],
            'rules type' => [['rules' => 'invalid'], 'rules', 'The rules field must be an array.'],
            'invalid tool key' => [['rules' => ['bad.key' => $rule]], 'rules', 'Invalid notification rule.'],
            'mode required' => [['rules' => ['run_audit' => [...$rule, 'mode' => null]]], 'rules.run_audit.mode', 'The rules.run_audit.mode field is required.'],
            'invalid mode' => [['rules' => ['run_audit' => [...$rule, 'mode' => 'later']]], 'rules.run_audit.mode', 'The selected rules.run_audit.mode is invalid.'],
            'negative threshold' => [['rules' => ['run_audit' => [...$rule, 'threshold' => -1]]], 'rules.run_audit.threshold', 'The rules.run_audit.threshold field must be at least 0.'],
            'threshold maximum' => [['rules' => ['run_audit' => [...$rule, 'threshold' => 100001]]], 'rules.run_audit.threshold', 'The rules.run_audit.threshold field must not be greater than 100000.'],
            'threshold fraction' => [['rules' => ['run_audit' => [...$rule, 'threshold' => 1.5]]], 'rules.run_audit.threshold', 'The rules.run_audit.threshold field must be an integer.'],
            'email required for digest' => [['rules' => ['run_audit' => [...$rule, 'mode' => 'digest', 'email' => '']]], 'rules.run_audit.email', 'The rules.run_audit.email field is required unless rules.run_audit.mode is in off.'],
            'invalid default email' => [['rules' => ['run_audit' => $rule], 'default_alert_email' => 'invalid'], 'default_alert_email', 'The default alert email field must be a valid email address.'],
        ];
    }

    public function test_admin_can_save_validated_store_scoped_rules(): void
    {
        $operator = User::factory()->operator()->create();
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $operator->stores()->attach($store);
        $admin->stores()->attach($store);

        $this->actingAs($operator)->get('/admin/email-rules')->assertForbidden();
        $this->actingAs($admin)->get('/admin/email-rules')->assertOk()->assertSeeText('Run Audit');
        $this->actingAs($admin)->put('/admin/email-rules', ['rules' => ['run_audit' => ['mode' => 'immediate', 'threshold' => 0, 'include_zero' => '1', 'email' => 'ops@example.com']]])->assertRedirect()->assertSessionHas('status');
        $this->assertSame(['run_audit' => ['mode' => 'immediate', 'threshold' => 0, 'include_zero' => true, 'email' => 'ops@example.com']], $store->fresh()->email_rules->toArray());
        $this->actingAs($admin)->put('/admin/email-rules', ['rules' => ['run_audit' => ['mode' => 'immediate', 'threshold' => 0, 'email' => 'bad']]])->assertSessionHasErrors('rules.run_audit.email');
    }

    public function test_fresh_store_page_lists_every_catalog_tool_not_just_run_audit(): void
    {
        [$admin] = $this->makeUserAndStore();

        $response = $this->actingAs($admin)->get('/admin/email-rules')->assertOk();

        $response->assertSeeText('Address Check')->assertSeeText('Bundle Check')->assertSeeText('Zombie Products');
        $this->assertCount(count(config('tool-catalog')), $response->viewData('rules'));
    }

    public function test_admin_can_save_a_default_alert_email_used_as_fallback(): void
    {
        [$admin, $store] = $this->makeUserAndStore();

        $this->actingAs($admin)->put('/admin/email-rules', ['rules' => ['run_audit' => ['mode' => 'off', 'threshold' => 0]], 'default_alert_email' => 'ops@example.com'])->assertRedirect()->assertSessionHas('status');

        $this->assertSame('ops@example.com', $store->fresh()->default_alert_email);
    }

    public function test_invalid_rules_are_rejected_without_replacing_saved_settings(): void
    {
        [$admin, $store] = $this->makeUserAndStore();
        $valid = ['mode' => 'immediate', 'threshold' => 1, 'email' => 'ops@example.com'];
        $this->actingAs($admin)->put('/admin/email-rules', ['rules' => ['run_audit' => $valid]])->assertSessionHasNoErrors();
        $saved = $store->fresh()->email_rules->toArray();

        foreach ([
            ['run_audit' => $valid, 'bad.key' => $valid],
            ['run_audit' => $valid, 'fraud_risk' => 'invalid'],
            ['run_audit' => [...$valid, 'include_zero' => 'invalid']],
            ['run_audit' => [...$valid, 'email' => ['invalid']]],
        ] as $rules) {
            $this->actingAs($admin)->put('/admin/email-rules', ['rules' => $rules])->assertSessionHasErrors();
            $this->assertSame($saved, $store->fresh()->email_rules->toArray());
        }
    }

    /** @return array{User, Store} */
    private function makeUserAndStore(): array
    {
        $admin = User::factory()->admin()->create();
        $store = Store::factory()->create();
        $admin->stores()->attach($store);

        return [$admin, $store];
    }
}
