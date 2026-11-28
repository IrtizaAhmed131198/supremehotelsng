<?php

namespace App\Http\Controllers;

use App\Services\OfflineBrands;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineBrandsController extends Controller
{
    public function synchronize(Request $request, OfflineBrands $brands)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate([
            'operationId' => 'required|uuid', 'type' => ['required', Rule::in(['brand.create', 'brand.update', 'brand.delete'])],
            'targetId' => 'required_unless:type,brand.create|nullable|integer|min:1', 'version' => 'required_unless:type,brand.create|nullable|string|size:64',
            'name' => 'required_unless:type,brand.delete|string|max:191', 'description' => 'sometimes|nullable|string|max:5000', 'use_for_repair' => 'sometimes|boolean',
        ]);
        return response()->json($brands->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
