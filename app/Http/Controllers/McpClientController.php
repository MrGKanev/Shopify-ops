<?php

namespace App\Http\Controllers;

use App\Integrations\Mcp\ArchiveCatalogSearch;
use App\Integrations\Mcp\ArchiveKlaviyoResult;
use App\Integrations\Mcp\RemoteMcpClient;
use App\Models\McpConnection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Mcp\Client\Primitives\Tool;
use Throwable;

class McpClientController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate([
            'provider' => ['required', Rule::in(['shopify_catalog', 'klaviyo'])],
            'account' => ['nullable', 'string', 'max:100', 'regex:/\A[a-zA-Z0-9_-]+\z/'],
            'allow_writes' => ['required', 'boolean'],
        ]);
        abort_if($input['allow_writes'] && ! $this->authenticatedUser($request)->can('manage-administration'), 403);
        if ($input['provider'] === 'shopify_catalog') {
            $input['allow_writes'] = false;
            $input['account'] = null;
        }
        $store = $this->resolveStore($request);
        $connection = $store->mcpConnections()->firstOrNew(['user_id' => $this->authenticatedUser($request)->id, 'provider' => $input['provider']]);
        $connection->fill($input);
        if ($connection->isDirty(['account', 'allow_writes'])) {
            $connection->credentials = null;
        }
        $connection->save();
        activity('operator-actions')->causedBy($request->user())->performedOn($connection)->log('save_mcp_connection');

        return redirect()->route('mcp-settings.index')->with('status', __('MCP connection saved.'));
    }

    public function show(Request $request, int $connection, RemoteMcpClient $clients): View
    {
        $model = $this->connection($request, $connection);
        $tools = collect();
        $failure = null;
        try {
            $tools = $clients->client($model)->tools(200)->filter(fn (Tool $tool): bool => $this->allowed($request, $model, $tool));
        } catch (Throwable $exception) {
            Log::warning('MCP tool discovery failed.', ['exception_type' => $exception::class, 'provider' => $model->provider]);
            $failure = __('Tools could not be loaded. Connect the account or try again.');
        }

        return view('mcp.client', ['connection' => $model, 'tools' => $tools, 'failure' => $failure, 'preview' => null, 'result' => null]);
    }

    public function connect(Request $request, int $connection, RemoteMcpClient $clients): RedirectResponse
    {
        $model = $this->connection($request, $connection);
        abort_unless($model->provider === 'klaviyo', 404);
        try {
            $request->session()->put('mcp_oauth_binding', ['connection' => $model->id, 'user' => $this->authenticatedUser($request)->id, 'store' => $model->store_id, 'endpoint' => $model->endpoint(), 'until' => now()->addMinutes(10)->timestamp]);

            return $clients->authorizationClient($model)->oAuthClient()->redirect();
        } catch (Throwable $exception) {
            Log::warning('MCP OAuth connection failed.', ['exception_type' => $exception::class]);

            return back()->withErrors(['mcp' => __('OAuth could not be started. Check the application URL and try again.')]);
        }
    }

    public function callback(Request $request, int $connection, RemoteMcpClient $clients): RedirectResponse
    {
        $model = $this->connection($request, $connection);
        $binding = $request->session()->pull('mcp_oauth_binding');
        abort_unless(is_array($binding) && $binding['connection'] === $model->id && $binding['user'] === $this->authenticatedUser($request)->id
            && $binding['store'] === $model->store_id && $binding['endpoint'] === $model->endpoint() && $binding['until'] >= now()->timestamp, 403);
        try {
            $token = $clients->authorizationClient($model)->oAuthClient()->exchangeCallback();
            $clients->saveToken($model, $token);
            activity('operator-actions')->causedBy($request->user())->performedOn($model)->log('authorize_mcp_connection');

            return redirect()->route('mcp-client.show', $model)->with('status', __('MCP account connected.'));
        } catch (Throwable $exception) {
            Log::warning('MCP OAuth callback failed.', ['exception_type' => $exception::class]);

            return redirect()->route('mcp-settings.index')->withErrors(['mcp' => __('Authorization failed or expired. Start the connection again.')]);
        }
    }

    public function preview(Request $request, int $connection, RemoteMcpClient $clients): View|RedirectResponse
    {
        $input = $request->validate(['tool' => ['required', 'string', 'max:255'], 'arguments' => ['required', 'string', 'json', 'max:16000']]);
        $model = $this->connection($request, $connection);
        $decoded = json_decode($input['arguments'], false, 32);
        if (! $decoded instanceof \stdClass) {
            throw ValidationException::withMessages(['arguments' => __('Tool arguments must be a JSON object.')]);
        }
        $arguments = $clients->arguments($model, get_object_vars($decoded));
        try {
            $client = $clients->client($model);
            $tool = $client->tools(200)->get($input['tool']);
            if (! $tool instanceof Tool || ! $this->allowed($request, $model, $tool)) {
                throw ValidationException::withMessages(['tool' => __('This tool is unavailable or not permitted.')]);
            }
            $preview = ['id' => (string) Str::uuid(), 'tool' => $tool->name, 'arguments' => $arguments,
                'schema_hash' => $this->schemaHash($tool), 'connection_hash' => $this->connectionHash($model),
                'connection_id' => $model->id, 'user_id' => $this->authenticatedUser($request)->id,
                'store_id' => $model->store_id, 'expires_at' => now()->addMinutes(10)->timestamp];
            $previews = $request->session()->get('mcp_tool_previews', []);
            $previews = array_slice($previews, -19, null, true);
            $previews[$preview['id']] = $preview;
            $request->session()->put('mcp_tool_previews', $previews);

            return view('mcp.client', ['connection' => $model, 'tools' => collect([$tool]), 'failure' => null, 'preview' => $preview, 'result' => null]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('MCP tool preview failed.', ['exception_type' => $exception::class]);

            return back()->withErrors(['mcp' => __('The tool could not be prepared. Reconnect or try again.')]);
        }
    }

    public function call(Request $request, int $connection, RemoteMcpClient $clients, ArchiveCatalogSearch $archive, ArchiveKlaviyoResult $klaviyoArchive): View|RedirectResponse
    {
        $input = $request->validate(['preview_id' => ['required', 'uuid'], 'confirm' => ['required', 'accepted']]);
        $model = $this->connection($request, $connection);
        $preview = $request->session()->get('mcp_tool_previews.'.$input['preview_id']);
        abort_unless(is_array($preview) && $preview['connection_id'] === $model->id && $preview['user_id'] === $this->authenticatedUser($request)->id
            && $preview['store_id'] === $model->store_id && $preview['expires_at'] >= now()->timestamp, 403);
        try {
            $client = $clients->client($model);
            $tool = $client->tools(200)->get($preview['tool']);
            if (! $tool instanceof Tool || ! $this->allowed($request, $model, $tool)
                || $this->schemaHash($tool) !== $preview['schema_hash'] || $this->connectionHash($model) !== $preview['connection_hash']) {
                throw ValidationException::withMessages(['mcp' => __('The connection or tool changed. Prepare a new preview.')]);
            }
            if (! Cache::add('mcp-tool-consumed-'.$preview['id'], true, 3600)) {
                throw ValidationException::withMessages(['mcp' => __('This tool request has already been submitted.')]);
            }
            $request->session()->forget('mcp_tool_previews.'.$preview['id']);
            activity('operator-actions')->causedBy($request->user())->performedOn($model)->withProperties(['tool' => $tool->name, 'request_id' => $preview['id']])->log('mcp_tool_call_started');
            $result = $client->callTool($tool, $preview['arguments']);
            activity('operator-actions')->causedBy($request->user())->performedOn($model)->withProperties(['tool' => $tool->name, 'is_error' => $result->isError, 'request_id' => $preview['id']])->log('mcp_tool_call_finished');
            try {
                if ($this->connectionHash($model->fresh() ?? $model) === $preview['connection_hash']) {
                    $archive->handle($model, $tool->name, $preview['arguments'], $result);
                    $klaviyoArchive->handle($model, $tool->name, $preview['arguments'], $result);
                }
            } catch (Throwable $exception) {
                Log::warning('MCP result could not be archived.', ['connection_id' => $model->id, 'exception_type' => $exception::class]);
            }

            return view('mcp.client', ['connection' => $model, 'tools' => collect(), 'failure' => null, 'preview' => null, 'result' => $result]);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('MCP tool execution failed.', ['exception_type' => $exception::class]);

            return redirect()->route('mcp-client.show', $model)->withErrors(['mcp' => __('The result could not be confirmed. Check the provider before retrying; the request is not retried automatically.')]);
        }
    }

    public function destroy(Request $request, int $connection): RedirectResponse
    {
        $model = $this->connection($request, $connection);
        activity('operator-actions')->causedBy($request->user())->performedOn($model)->log('disconnect_mcp_connection');
        $model->delete();

        return redirect()->route('mcp-settings.index')->with('status', __('MCP connection removed.'));
    }

    private function connection(Request $request, int $id): McpConnection
    {
        return $this->resolveStore($request)->mcpConnections()->where('user_id', $this->authenticatedUser($request)->id)->findOrFail($id);
    }

    private function allowed(Request $request, McpConnection $connection, Tool $tool): bool
    {
        if ($connection->provider === 'shopify_catalog') {
            return in_array($tool->name, ArchiveCatalogSearch::TOOLS, true);
        }

        return ($tool->annotations['readOnlyHint'] ?? false) === true
            || ($connection->allow_writes && $this->authenticatedUser($request)->can('manage-administration'));
    }

    private function schemaHash(Tool $tool): string
    {
        return hash('sha256', json_encode([$tool->inputSchema, $tool->annotations], JSON_THROW_ON_ERROR));
    }

    private function connectionHash(McpConnection $connection): string
    {
        return hash('sha256', json_encode([$connection->endpoint(), $connection->credentials, config('app.url')], JSON_THROW_ON_ERROR));
    }
}
