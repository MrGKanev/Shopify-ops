<?php

namespace App\Http\Controllers;

use App\Application\Operations\RaiseOperationalIssue;
use App\Application\Operations\TrackWarehouseReceiptReview;
use App\Enums\IssueStatus;
use App\Http\Requests\IssueCommentRequest;
use App\Http\Requests\IssueWorkCardRequest;
use App\Http\Requests\UpdateOperationalIssueRequest;
use App\Models\Store;
use App\Notifications\IssueAttention;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OperationalIssueController extends Controller
{
    public function index(Request $request): View
    {
        $store = $this->store($request);
        $validated = $request->validate(['status' => ['nullable', 'string'], 'source' => ['nullable', 'string']]);
        $status = $validated['status'] ?? '';
        $mine = $request->boolean('mine');
        $overdue = $request->boolean('overdue');
        $source = $validated['source'] ?? '';
        $issues = $store->operationalIssues()
            ->with('owner:id,name')
            ->when(IssueStatus::tryFrom($status) !== null, fn ($query) => $query->where('status', $status))
            ->when($mine, fn ($query) => $query->where('owner_user_id', $this->authenticatedUser($request)->getKey()))
            ->when($overdue, fn ($query) => $query->whereIn('status', IssueStatus::active())->whereNotNull('due_date')->whereDate('due_date', '<', $store->shopToday()->toDateString()))
            ->when($source === 'delivery_watch', fn ($query) => $query->whereIn('source_tool', ['delivery_watch', 'shipment_movement']))
            ->orderByRaw("case priority when 'urgent' then 1 when 'high' then 2 when 'normal' then 3 else 4 end")
            ->latest('last_seen_at')
            ->paginate(50)
            ->withQueryString();

        return view('operational-issues.index', [
            'issues' => $issues,
            'status' => $status,
            'mine' => $mine,
            'overdue' => $overdue,
            'source' => $source,
            'owners' => $store->users()->orderBy('name')->get(['users.id', 'users.name']),
            'alerts' => $this->authenticatedUser($request)->unreadNotifications()->where('data->store_id', $store->id)->latest()->limit(20)->get(),
            'openCount' => $store->operationalIssues()->whereIn('status', IssueStatus::active())->count(),
        ]);
    }

    public function update(UpdateOperationalIssueRequest $request, int $issue): RedirectResponse
    {
        $store = $this->store($request);
        $operationalIssue = $store->operationalIssues()->findOrFail($issue);
        $validated = $request->validated();
        $ownerId = $validated['owner_user_id'] ?? null;

        if ($ownerId !== null && ! $store->users()->whereKey($ownerId)->exists()) {
            abort(404);
        }

        $revision = $validated['expected_revision'];
        unset($validated['expected_revision']);
        app(RaiseOperationalIssue::class)->update($operationalIssue, [...$validated, 'owner_user_id' => $ownerId], $this->authenticatedUser($request), $revision);
        activity('operator-actions')->causedBy($request->user())->performedOn($operationalIssue)
            ->withProperties(['status' => $validated['status'], 'priority' => $validated['priority']])
            ->log('update_operational_issue');

        return back()->with('status', __('Issue updated.'));
    }

    public function show(Request $request, int $issue, TrackWarehouseReceiptReview $receiptReview): View
    {
        $store = $this->store($request);
        $model = $store->operationalIssues()->with('owner')->findOrFail($issue);

        return view('operational-issues.show', [
            'issue' => $model,
            'receiptComparison' => $model->source_tool === 'warehouse_receipt_comparison' ? $receiptReview->latest($model) : null,
            'entries' => $model->entries()->with('author:id,name')->latest('id')->paginate(30),
            'owners' => $store->users()->whereIn('role', ['operator', 'admin'])->orderBy('name')->get(),
        ]);
    }

    public function workCard(IssueWorkCardRequest $request, int $issue): RedirectResponse
    {
        $store = $this->store($request);
        $model = $store->operationalIssues()->findOrFail($issue);
        $input = $request->validated();
        if (($input['owner_user_id'] ?? null) !== null && ! $store->users()->whereKey($input['owner_user_id'])->whereIn('role', ['operator', 'admin'])->exists()) {
            throw ValidationException::withMessages(['owner_user_id' => __('Choose an operator or administrator from this store.')]);
        }
        $tasks = array_map(fn (array $task): array => ['text' => $task['text'], 'done' => (bool) $task['done']], array_values(array_filter($input['checklist'] ?? [], fn (array $task): bool => ! ($task['remove'] ?? false))));
        if (! empty($input['new_task'])) {
            $tasks[] = ['text' => $input['new_task'], 'done' => false];
        }
        if (count($tasks) > 30) {
            throw ValidationException::withMessages(['new_task' => __('A checklist can contain at most 30 tasks.')]);
        }
        if (! empty($input['reminder_at']) && empty($input['owner_user_id'])) {
            throw ValidationException::withMessages(['reminder_at' => __('Choose an owner for the reminder.')]);
        }
        $revision = $input['expected_revision'];
        unset($input['new_task'], $input['expected_revision']);
        $input['checklist'] = $tasks;
        app(RaiseOperationalIssue::class)->update($model, $input, $this->authenticatedUser($request), $revision);
        activity('operator-actions')->causedBy($request->user())->performedOn($model)->log('update_issue_work_card');

        return back()->with('status', __('Work card updated.'));
    }

    public function comment(IssueCommentRequest $request, int $issue): RedirectResponse
    {
        $store = $this->store($request);
        $model = $store->operationalIssues()->findOrFail($issue);
        $input = $request->validated();
        $ids = $input['mentions'] ?? [];
        $recipients = $store->users()->whereKey($ids)->whereIn('role', ['operator', 'admin'])->get();
        if ($recipients->count() !== count($ids)) {
            throw ValidationException::withMessages(['mentions' => __('Choose an operator or administrator from this store.')]);
        }
        DB::transaction(function () use ($model, $input, $recipients, $request): void {
            $model->recordEntry('comment', ['author_user_id' => $this->authenticatedUser($request)->id, 'body' => $input['body'], 'metadata' => ['mentions' => $recipients->pluck('name')->all()]]);
            foreach ($recipients as $recipient) {
                $recipient->notify(new IssueAttention($model, 'Mentioned in a comment'));
            }
        });

        return back()->with('status', __('Comment added.'));
    }

    public function readAlert(Request $request, string $alert): RedirectResponse
    {
        $store = $this->store($request);
        $notification = $this->authenticatedUser($request)->notifications()->where('data->store_id', $store->id)->findOrFail($alert);
        $notification->markAsRead();

        return back();
    }

    private function store(Request $request): Store
    {

        return $this->resolveStore($request);
    }
}
