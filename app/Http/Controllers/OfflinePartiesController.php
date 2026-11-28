<?php

namespace App\Http\Controllers;

use App\Services\OfflineParties;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflinePartiesController extends Controller
{
    public function synchronize(Request $request, OfflineParties $parties)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid',
            'type' => ['required', Rule::in(['party.create', 'party.update', 'party.delete', 'customerGroup.create', 'customerGroup.update', 'customerGroup.delete'])],
            'kind' => ['required', Rule::in(['customer', 'supplier', 'both', 'group'])], 'targetId' => 'nullable|integer|min:1', 'version' => 'nullable|string|size:64', 'form' => 'sometimes|array|max:100']);
        $group = str_starts_with($input['type'], 'customerGroup.'); abort_unless($group === ($input['kind'] === 'group'), 422);
        if (!str_ends_with($input['type'], '.create')) $request->validate(['targetId' => 'required|integer|min:1', 'version' => 'required|string|size:64']);
        if (!str_ends_with($input['type'], '.delete')) $request->validate(['form' => 'required|array|max:100']);
        return response()->json($parties->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
