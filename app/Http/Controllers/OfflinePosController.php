<?php
namespace App\Http\Controllers;

use App\Services\OfflinePos;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflinePosController extends Controller
{
    public function synchronize(Request $request, OfflinePos $pos)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => ['required', Rule::in(['pos.create', 'pos.update', 'pos.delete'])],
            'targetId' => 'required_unless:type,pos.create|nullable|integer|min:1', 'version' => 'required_unless:type,pos.create|nullable|string|size:64',
            'registerId' => 'required|integer|min:1', 'form' => 'sometimes|array|max:200']);
        try {
            return response()->json($pos->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
        } catch (\App\Exceptions\PurchaseSellMismatch $e) {
            // The surrounding transaction has rolled back. Repeating this unchanged request cannot repair inventory.
            return response()->json(['accepted' => false, 'operationId' => $input['operationId'], 'errorCode' => 'stock_mapping',
                'message' => $e->getMessage().' The sale remains on this device. Reconcile purchase/opening-stock allocation at this location before retrying.'], 409)->header('Cache-Control', 'private, no-store');
        }
    }
}
