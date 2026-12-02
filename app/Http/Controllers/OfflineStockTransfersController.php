<?php
namespace App\Http\Controllers;
use App\Services\OfflineStockTransfers;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineStockTransfersController extends Controller
{
    public function synchronize(Request $request, OfflineStockTransfers $transfers)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active && (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => ['required', Rule::in(['transfer.create', 'transfer.delete'])], 'form' => 'required_if:type,transfer.create|array|max:100', 'targetId' => 'required_if:type,transfer.delete|integer|min:1', 'version' => 'required_if:type,transfer.delete|string|size:64']);
        return response()->json($transfers->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
