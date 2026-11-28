<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class OfflineController extends Controller
{
    public function session(Request $request)
    {
        $user = $request->user();
        abort_unless($user->status === 'active' && $user->allow_login && $user->business?->is_active, 403);

        return response()->json([
            'userId' => (string) $user->id,
            'businessId' => (string) $user->business_id,
            'verifiedAt' => now()->getTimestampMs(),
            'expiresAt' => now()->addHours(config('offline.access_hours', 8))->getTimestampMs(),
            'csrfToken' => csrf_token(),
            'workspaceRevision' => app(\App\Services\OfflineWorkspace::class)->revision($user),
            'workspaceLogin' => hash_hmac('sha256', $request->session()->getId(), config('app.key')),
        ])->header('Cache-Control', 'private, no-store');
    }
}
