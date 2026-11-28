<?php
namespace App\Http\Controllers;

use App\Services\OfflineInventoryRequests;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineInventoryRequestsController extends Controller
{
    public function synchronize(Request $request, OfflineInventoryRequests $inventory)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active && (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => ['required', Rule::in(['inventory.create', 'inventory.update', 'inventory.delete', 'inventory.approve', 'inventory.accept'])],
            'targetId' => 'required_unless:type,inventory.create|nullable|integer|min:1', 'version' => 'required_unless:type,inventory.create|nullable|string|size:64', 'form' => 'sometimes|array|max:10']);
        return response()->json($inventory->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
