<?php

namespace App\Http\Controllers;

use App\Services\OfflineVariations;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineVariationsController extends Controller
{
    public function synchronize(Request $request, OfflineVariations $variations)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') &&
            (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate([
            'operationId' => 'required|uuid', 'type' => ['required', Rule::in(['variation.create', 'variation.update', 'variation.delete'])],
            'targetId' => 'required_unless:type,variation.create|nullable|integer|min:1',
            'version' => 'required_unless:type,variation.create|nullable|string|size:64',
            'name' => 'required_unless:type,variation.delete|string|max:191',
            'values' => 'required_unless:type,variation.delete|array|min:1|max:200',
            'values.*' => 'array:id,name', 'values.*.id' => 'nullable|integer|min:1', 'values.*.name' => 'required|string|max:191',
        ]);
        return response()->json($variations->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
