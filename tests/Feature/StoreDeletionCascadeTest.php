<?php

namespace Tests\Feature;

use App\Models\IssueWorkflowRule;
use App\Models\ReplenishmentItem;
use App\Models\Store;
use App\Models\User;
use App\Models\WarehouseReceipt;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StoreDeletionCascadeTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_deleting_a_store_removes_its_suppliers_items_and_reversed_receipts(): void
    {
        $store = Store::factory()->create();
        $item = ReplenishmentItem::factory()->for($store)->create();
        $original = WarehouseReceipt::factory()->for($store)->create();
        $reversal = WarehouseReceipt::factory()->for($store)->create(['reverses_id' => $original->id]);
        $otherItem = ReplenishmentItem::factory()->create();

        $store->delete();

        $this->assertModelMissing($item);
        $this->assertDatabaseMissing('suppliers', ['id' => $item->supplier_id]);
        $this->assertModelMissing($original);
        $this->assertModelMissing($reversal);
        $this->assertModelExists($otherItem);
    }

    public function test_removing_the_escalation_user_keeps_the_rule_without_an_escalation_target(): void
    {
        $user = User::factory()->operator()->create();
        $rule = IssueWorkflowRule::factory()->create(['escalation_user_id' => $user->id]);

        $user->delete();

        $this->assertModelExists($rule);
        $this->assertNull($rule->fresh()->escalation_user_id);
    }

    #[TestWith(['replenishment_items', 'supplier_id', 'cascade'])]
    #[TestWith(['warehouse_receipts', 'reverses_id', 'cascade'])]
    #[TestWith(['issue_workflow_rules', 'escalation_user_id', 'set null'])]
    public function test_foreign_keys_use_the_expected_delete_action(string $table, string $column, string $onDelete): void
    {
        $foreignKey = collect(Schema::getForeignKeys($table))->first(fn (array $key): bool => $key['columns'] === [$column]);

        $this->assertNotNull($foreignKey);
        $this->assertSame($onDelete, strtolower((string) $foreignKey['on_delete']));
    }
}
