<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\View\View;

class PushLogController extends Controller
{
    public function __invoke(Request $request): View
    {
        $store = $this->resolveStore($request);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:255']]);
        $q = trim($input['q'] ?? '');
        $query = $store->pushLogs()->latest('pushed_at')->latest('id');
        if ($q !== '') {
            $query->where(fn ($sub) => $sub->where('order_number', 'like', "%{$q}%")->orWhere('shopify_id', $q)->orWhere('shipstation_order_id', $q));
        }

        return view('push-logs.index', ['pushes' => $query->paginate(100)->withQueryString(), 'q' => $q]);
    }
}
