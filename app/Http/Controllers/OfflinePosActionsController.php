<?php

namespace App\Http\Controllers;

use App\Services\OfflinePosActions;
use Illuminate\Http\Request;

class OfflinePosActionsController extends Controller
{
    public function synchronize(Request $request, OfflinePosActions $actions)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => 'required|in:posShipping.update,posReturn.create,posInvoice.prepare,posNotification.send',
            'targetId' => 'required|integer|min:1', 'version' => 'required|string|size:64', 'returnVersion' => 'required_if:type,posReturn.create|nullable|string|size:64', 'form' => 'required|array|max:200']);
        return response()->json($actions->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
