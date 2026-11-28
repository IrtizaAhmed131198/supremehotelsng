<?php

namespace App\Http\Controllers;

use App\Services\OfflinePriceGroups;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflinePriceGroupsController extends Controller
{
    public function synchronize(Request $request, OfflinePriceGroups $groups)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') &&
            (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate([
            'operationId' => 'required|uuid', 'type' => ['required', Rule::in(['priceGroup.create', 'priceGroup.update', 'priceGroup.delete', 'priceGroup.status'])],
            'targetId' => 'required_unless:type,priceGroup.create|nullable|integer|min:1',
            'version' => 'required_unless:type,priceGroup.create|nullable|string|size:64',
            'name' => 'required_if:type,priceGroup.create,priceGroup.update|string|max:191',
            'description' => 'sometimes|nullable|string|max:5000',
            'is_active' => 'required_if:type,priceGroup.status|boolean',
        ]);
        return response()->json($groups->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
