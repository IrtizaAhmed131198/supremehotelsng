<?php

namespace App\Http\Controllers;

use App\Services\OfflineUsers;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflineUsersController extends Controller
{
    public function synchronize(Request $request, OfflineUsers $users)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') &&
            (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate([
            'operationId' => 'required|uuid', 'type' => ['required', Rule::in(['user.create', 'user.update', 'user.delete'])],
            'targetId' => 'required_unless:type,user.create|nullable|integer|min:1',
            'version' => 'required_unless:type,user.create|nullable|string|size:64',
            'form' => 'required_unless:type,user.delete|array:key,iv,body',
            'form.key' => 'required_with:form|string|max:1024', 'form.iv' => 'required_with:form|string|max:32',
            'form.body' => 'required_with:form|string|max:180000',
        ]);
        return response()->json($users->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
