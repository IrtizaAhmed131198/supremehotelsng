<?php

namespace App\Http\Controllers;

use App\Services\OfflineDesignations;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineDesignationsController extends Controller
{
    public function synchronize(Request $request, OfflineDesignations $designations)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') &&
            (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate([
            'operationId' => 'required|uuid',
            'type' => ['required', Rule::in(['designation.create', 'designation.update', 'designation.delete'])],
            'targetId' => 'required_unless:type,designation.create|nullable|integer|min:1',
            'version' => 'required_unless:type,designation.create|nullable|string|size:64',
            'name' => 'required_unless:type,designation.delete|string|max:191',
            'short_code' => 'sometimes|nullable|string|max:191',
            'description' => 'sometimes|nullable|string|max:5000',
            'business_location' => 'sometimes|array|max:200',
            'business_location.*' => 'integer|min:1|distinct',
        ]);

        return response()->json($designations->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
