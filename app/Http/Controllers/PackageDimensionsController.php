<?php

namespace App\Http\Controllers;

use App\Application\Orders\ListOrdersMissingDimensions;
use App\Integrations\Exceptions\IntegrationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use LogicException;
use Throwable;

class PackageDimensionsController extends Controller
{
    public function show(Request $request, ListOrdersMissingDimensions $list): View
    {
        $store = $this->resolveStore($request);
        $result = null;
        $failure = null;
        if ($request->boolean('generate')) {
            try {
                $result = $list->handle($store);
            } catch (LogicException) {
                $failure = 'configuration';
            } catch (Throwable $exception) {
                $failure = 'lookup';
                Log::warning('Package dimensions check failed.', ['exception_type' => $exception::class, 'status' => $exception instanceof IntegrationException ? $exception->status : null]);
            }
        }

        return view('print-queue.dimensions', ['result' => $result, 'failure' => $failure]);
    }
}
