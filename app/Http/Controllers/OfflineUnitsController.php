<?php

namespace App\Http\Controllers;

use App\Services\OfflineUnits;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineUnitsController extends Controller
{
    public function synchronize(Request $request, OfflineUnits $units)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') &&
            (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate([
            'operationId' => 'required|uuid', 'type' => ['required', Rule::in(['unit.create', 'unit.update', 'unit.delete'])],
            'targetId' => 'required_unless:type,unit.create|nullable|integer|min:1',
            'version' => 'required_unless:type,unit.create|nullable|string|size:64',
            'actual_name' => 'required_unless:type,unit.delete|string|max:191', 'short_name' => 'required_unless:type,unit.delete|string|max:191',
            'allow_decimal' => 'required_unless:type,unit.delete|boolean',
            'base_unit_id' => 'sometimes|nullable|integer|min:1',
            'base_unit_multiplier' => 'required_with:base_unit_id|nullable|numeric|gt:0|max:9999999999.9999',
        ]);
        return response()->json($units->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
