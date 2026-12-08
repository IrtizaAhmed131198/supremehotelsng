<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class OfflineController extends Controller
{
    public function session(Request $request)
    {
        $user = $request->user();
        abort_unless($user->status === 'active' && $user->allow_login && $user->business?->is_active, 403);
        $access_hours = (int) config('offline.access_hours', 0);

        return response()->json([
            'userId' => (string) $user->id,
            'businessId' => (string) $user->business_id,
            'verifiedAt' => now()->getTimestampMs(),
            'expiresAt' => $access_hours > 0 ? now()->addHours($access_hours)->getTimestampMs() : null,
            'persistentAccess' => $access_hours <= 0,
            'csrfToken' => csrf_token(),
            'workspaceRevision' => app(\App\Services\OfflineWorkspace::class)->revision($user),
            'workspaceLogin' => hash_hmac('sha256', $request->session()->getId(), config('app.key')),
        ])->header('Cache-Control', 'private, no-store');
    }
}
