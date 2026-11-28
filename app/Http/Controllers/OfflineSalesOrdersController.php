<?php
namespace App\Http\Controllers;

use App\Services\OfflineSalesOrders;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineSalesOrdersController extends Controller
{
    public function synchronize(Request $request, OfflineSalesOrders $orders)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => ['required', Rule::in(['salesOrder.create', 'salesOrder.update', 'salesOrder.delete', 'salesOrder.status'])],
            'targetId' => 'required_unless:type,salesOrder.create|nullable|integer|min:1', 'version' => 'required_unless:type,salesOrder.create|nullable|string|size:64', 'form' => 'sometimes|array|max:200']);
        return response()->json($orders->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
