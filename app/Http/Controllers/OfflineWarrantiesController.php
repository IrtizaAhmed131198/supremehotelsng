<?php

namespace App\Http\Controllers;

use App\Services\OfflineWarranties;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineWarrantiesController extends Controller
{
    public function synchronize(Request $request, OfflineWarranties $warranties)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate([
            'operationId' => 'required|uuid', 'type' => ['required', Rule::in(['warranty.create', 'warranty.update', 'warranty.delete'])],
            'targetId' => 'required_unless:type,warranty.create|nullable|integer|min:1', 'version' => 'required_unless:type,warranty.create|nullable|string|size:64',
            'name' => 'required_unless:type,warranty.delete|string|max:191', 'description' => 'sometimes|nullable|string|max:5000',
            'duration' => 'required_unless:type,warranty.delete|integer|min:1|max:9999', 'duration_type' => ['required_unless:type,warranty.delete', Rule::in(['days', 'months', 'years'])],
        ]);
        return response()->json($warranties->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
