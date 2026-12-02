<?php
namespace App\Http\Controllers;

use App\Services\OfflinePurchases;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OfflinePurchasesController extends Controller
{
    public function synchronize(Request $request, OfflinePurchases $purchases)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active && (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'module' => ['required', Rule::in(array_keys(OfflinePurchases::MODULES))], 'form' => 'required|array|max:200']);
        return response()->json($purchases->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
