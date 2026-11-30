<?php
namespace App\Http\Controllers;

use App\Services\OfflineDiscounts;
use Illuminate\Http\Request;

class OfflineDiscountsController extends Controller
{
    public function synchronize(Request $request, OfflineDiscounts $discounts)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active && (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate(['operationId' => 'required|uuid', 'type' => 'required|in:discount.create,discount.update,discount.delete,discount.status',
            'targetId' => 'required_unless:type,discount.create|nullable|integer|min:1', 'version' => 'required_unless:type,discount.create|nullable|string|regex:/^[a-f0-9]{64}$/',
            'form' => 'required_if:type,discount.create,discount.update|array|max:30', 'is_active' => 'required_if:type,discount.status|boolean']);
        return response()->json($discounts->synchronize($actor, $input))->header('Cache-Control', 'private, no-store');
    }
}
