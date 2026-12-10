<?php

namespace App\Http\Controllers;

use App\Http\Requests\IssueWorkflowRuleRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class IssueWorkflowController extends Controller
{
    public function index(Request $request): View
    {
        $store = $this->resolveStore($request);

        return view('operational-issues.rules', [
            'rules' => $store->issueWorkflowRules()->orderBy('source_tool')->get(),
            'owners' => $store->users()->whereIn('role', ['operator', 'admin'])->orderBy('name')->get(),
            'sources' => $store->operationalIssues()->distinct()->orderBy('source_tool')->pluck('source_tool'),
        ]);
    }

    public function store(IssueWorkflowRuleRequest $request): RedirectResponse
    {
        $store = $this->resolveStore($request);
        $input = $request->validated();
        foreach (['owner_user_id', 'escalation_user_id'] as $field) {
            if (($input[$field] ?? null) !== null && ! $store->users()->whereKey($input[$field])->whereIn('role', ['operator', 'admin'])->exists()) {
                throw ValidationException::withMessages([$field => __('Choose an operator or administrator from this store.')]);
            }
        }
        $rule = $store->issueWorkflowRules()->updateOrCreate(['source_tool' => $input['source_tool']], $input);
        activity('operator-actions')->causedBy($request->user())->performedOn($rule)->log('save_issue_workflow_rule');

        return back()->with('status', __('Workflow rule saved.'));
    }

    public function destroy(Request $request, int $rule): RedirectResponse
    {
        $model = $this->resolveStore($request)->issueWorkflowRules()->findOrFail($rule);
        activity('operator-actions')->causedBy($request->user())->performedOn($model)->log('delete_issue_workflow_rule');
        $model->delete();

        return back()->with('status', __('Workflow rule deleted.'));
    }
}
