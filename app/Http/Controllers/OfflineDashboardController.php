<?php

namespace App\Http\Controllers;

use App\Services\OfflineCatalogue;
use Illuminate\Http\Request;

class OfflineDashboardController extends Controller
{
    private function user(Request $request)
    {
        $user = $request->user();
        abort_unless($user->status === 'active' && $user->allow_login && $user->business?->is_active &&
            $user->can('dashboard.data') && $user->hasRole('Admin#'.$user->business_id), 403);
        abort_unless((string) $user->id === $request->header('X-Offline-User') &&
            (string) $user->business_id === $request->header('X-Offline-Business') &&
            (string) $request->session()->get('user.business_id') === (string) $user->business_id, 403);
        return $user;
    }

    public function totals(Request $request, OfflineCatalogue $catalogue)
    {
        $user = $this->user($request);
        $data = $request->validate([
            'start' => 'required|date_format:Y-m-d', 'end' => 'required|date_format:Y-m-d|after_or_equal:start',
            'location_id' => 'nullable|integer|min:1',
        ]);
        if (empty($data['location_id'])) abort_unless($user->can('access_all_locations'), 403);
        else $catalogue->assertLocation($user, $data['location_id']);
        // Use the same server calculations as the live dashboard, rather than
        // adding daily balance snapshots or estimating outstanding payments.
        $request->merge(['user_id' => null]);
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        return response()->json(app(HomeController::class)->getTotals())->header('Cache-Control', 'private, no-store');
    }
}
