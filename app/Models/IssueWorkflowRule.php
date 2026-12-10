<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Database\Factories\IssueWorkflowRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['store_id', 'source_tool', 'owner_user_id', 'due_days', 'escalation_hours', 'escalation_user_id', 'enabled'])]
class IssueWorkflowRule extends Model
{
    /** @use HasFactory<IssueWorkflowRuleFactory> */
    use BelongsToStore, HasFactory;

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}
