<?php

namespace App\Http\Controllers\Admin;

use App\Application\Health\CheckApiHealth;
use App\Application\Health\SendTestDiscord;
use App\Application\Health\SendTestEmail;
use App\Application\Health\SendTestSlack;
use App\Http\Controllers\Controller;
use App\Http\Requests\SendTestEmailRequest;
use App\Models\Store;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

class ApiHealthController extends Controller
{
    public function show(Request $request, SendTestEmail $sendTestEmail, SendTestSlack $sendTestSlack, SendTestDiscord $sendTestDiscord): View
    {
        return $this->view(
            $this->store($request), null, $sendTestEmail, $sendTestSlack, $sendTestDiscord,
            $this->flashedResult($request, 'mail'), $this->flashedResult($request, 'slack'), $this->flashedResult($request, 'discord'),
        );
    }

    public function check(Request $request, CheckApiHealth $checkApiHealth, SendTestEmail $sendTestEmail, SendTestSlack $sendTestSlack, SendTestDiscord $sendTestDiscord): View
    {
        $store = $this->store($request);

        return $this->view($store, $checkApiHealth->handle($store), $sendTestEmail, $sendTestSlack, $sendTestDiscord);
    }

    public function sendTestEmail(SendTestEmailRequest $request, SendTestEmail $sendTestEmail): RedirectResponse
    {
        $sent = false;

        try {
            $sendTestEmail->handle((string) $request->validated('email'));
            $sent = true;
        } catch (Throwable $exception) {
            Log::warning('Test email delivery failed.', ['exception_type' => $exception::class]);
        }

        return $this->redirectWithResult('mail', $sent);
    }

    public function sendTestSlack(SendTestSlack $sendTestSlack): RedirectResponse
    {
        $sent = false;

        try {
            $sendTestSlack->handle();
            $sent = true;
        } catch (Throwable $exception) {
            Log::warning('Test Slack delivery failed.', ['exception_type' => $exception::class]);
        }

        return $this->redirectWithResult('slack', $sent);
    }

    public function sendTestDiscord(SendTestDiscord $sendTestDiscord): RedirectResponse
    {
        $sent = false;

        try {
            $sendTestDiscord->handle();
            $sent = true;
        } catch (Throwable $exception) {
            Log::warning('Test Discord delivery failed.', ['exception_type' => $exception::class]);
        }

        return $this->redirectWithResult('discord', $sent);
    }

    /**
     * Redirect back to the health page (POST/redirect/GET) so a refresh never re-sends the test notification.
     *
     * @param  'mail'|'slack'|'discord'  $channel
     */
    private function redirectWithResult(string $channel, bool $sent): RedirectResponse
    {
        return redirect()->route('admin.api-health')->with("api_health.{$channel}_result", $sent ? 'sent' : 'failed');
    }

    /** @param  'mail'|'slack'|'discord'  $channel */
    private function flashedResult(Request $request, string $channel): ?string
    {
        $result = $request->session()->get("api_health.{$channel}_result");

        return in_array($result, ['sent', 'failed'], true) ? $result : null;
    }

    /** @param array<string, mixed>|null $health */
    private function view(Store $store, ?array $health, SendTestEmail $sendTestEmail, SendTestSlack $sendTestSlack, SendTestDiscord $sendTestDiscord, ?string $mailResult = null, ?string $slackResult = null, ?string $discordResult = null): View
    {
        return view('admin.api-health', [
            'health' => $health,
            'flowHealth' => $this->flowHealth($store),
            'mailConfiguration' => $sendTestEmail->configuration(),
            'mailResult' => $mailResult,
            'slackConfiguration' => $sendTestSlack->configuration(),
            'slackResult' => $slackResult,
            'discordConfiguration' => $sendTestDiscord->configuration(),
            'discordResult' => $discordResult,
        ]);
    }

    /** @return array{summary:array{healthy:int,attention:int},flows:list<array{tool:string,status:string,runs:int,errors:int,last_run_at:string,last_error:string}>} */
    private function flowHealth(Store $store): array
    {
        $runs = $store->runLogs()->latest('id')->limit(500)->get()->groupBy('tool');
        $flows = [];
        $summary = ['healthy' => 0, 'attention' => 0];
        foreach ($runs as $tool => $history) {
            $latest = $history->first();
            if ($latest === null) {
                continue;
            }
            $errors = $history->filter(fn ($run): bool => $run->status === 'error' || $run->error !== '');
            $attention = $latest->status === 'error' || $latest->error !== '';
            $summary[$attention ? 'attention' : 'healthy']++;
            $flows[] = ['tool' => (string) $tool, 'status' => $latest->status, 'runs' => $history->count(), 'errors' => $errors->count(), 'last_run_at' => $latest->created_at?->toDateTimeString() ?? '', 'last_error' => (string) ($errors->first()->error ?? '')];
        }

        return compact('summary', 'flows');
    }

    private function store(Request $request): Store
    {

        return $this->resolveStore($request);
    }
}
