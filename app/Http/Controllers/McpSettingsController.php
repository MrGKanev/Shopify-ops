<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\View\View;

class McpSettingsController extends Controller
{
    public function profile(): JsonResponse
    {
        return response()->json(['ucp' => ['version' => '2026-08-25', 'capabilities' => [
            'dev.ucp.shopping.catalog.search' => [['version' => '2026-08-25']],
            'dev.ucp.shopping.catalog.lookup' => [['version' => '2026-08-25']],
            'dev.shopify.catalog' => [['version' => '2026-08-25', 'extends' => ['dev.ucp.shopping.catalog.lookup', 'dev.ucp.shopping.catalog.search']]],
        ]]]);
    }

    private const string FLASHED_TOKEN_KEY = 'mcp_token_ciphertext';

    /**
     * Show settings; a token created by the previous request is decrypted from the flash once and then discarded.
     */
    public function index(Request $request): View
    {
        return $this->settingsView($request, $this->pullFlashedToken($request));
    }

    /**
     * Create a token and redirect (POST/redirect/GET) with only its encrypted form flashed, so the plaintext is never
     * persisted in the session store and a refresh cannot create a second token.
     */
    public function store(Request $request): RedirectResponse
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:100'], 'can_write' => ['required', 'boolean'], 'expires_days' => ['required', 'integer', 'between:1,90']]);
        $store = $this->resolveStore($request);
        $plain = 'ops_'.Str::random(64);
        $token = $store->mcpAccessTokens()->create([
            'user_id' => $this->authenticatedUser($request)->id, 'name' => $input['name'], 'can_write' => $input['can_write'],
            'token_hash' => hash('sha256', $plain), 'expires_at' => now()->addDays($request->integer('expires_days')),
        ]);
        activity('operator-actions')->causedBy($request->user())->performedOn($token)->log('create_mcp_token');

        return redirect()->route('mcp-settings.index')->with(self::FLASHED_TOKEN_KEY, Crypt::encryptString($plain));
    }

    public function destroy(Request $request, int $token): RedirectResponse
    {
        $model = $this->resolveStore($request)->mcpAccessTokens()->where('user_id', $this->authenticatedUser($request)->id)->findOrFail($token);
        activity('operator-actions')->causedBy($request->user())->performedOn($model)->log('revoke_mcp_token');
        $model->delete();

        return back()->with('status', __('MCP token revoked.'));
    }

    private function pullFlashedToken(Request $request): ?string
    {
        $ciphertext = $request->session()->pull(self::FLASHED_TOKEN_KEY);
        if (! is_string($ciphertext)) {
            return null;
        }

        try {
            return Crypt::decryptString($ciphertext);
        } catch (DecryptException) {
            return null;
        }
    }

    private function settingsView(Request $request, ?string $plainToken = null): View
    {
        $store = $this->resolveStore($request);
        $userId = $this->authenticatedUser($request)->id;

        return view('mcp.settings', [
            'tokens' => $store->mcpAccessTokens()->where('user_id', $userId)->latest('id')->get(),
            'connections' => $store->mcpConnections()->where('user_id', $userId)->orderBy('provider')->get(),
            'plainToken' => $plainToken,
        ]);
    }
}
