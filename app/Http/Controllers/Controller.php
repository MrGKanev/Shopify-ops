<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;

abstract class Controller
{
    /** The active store EnsureActiveStore already loaded from the user's own stores for this request, so controllers do not query it again. */
    protected function resolveStore(Request $request): Store
    {
        $activeStore = $request->attributes->get('activeStore');
        abort_unless($activeStore instanceof Store && $activeStore->exists, 403);

        return $activeStore;
    }

    protected function authenticatedUser(Request $request): User
    {
        return $request->user() ?? abort(401);
    }
}
