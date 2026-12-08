<?php

namespace App\Http\Controllers;

use App\Services\OfflineHrmSalesTargets;
use Illuminate\Http\Request;

class OfflineHrmSalesTargetsController extends Controller
{
    public function synchronize(Request $request, OfflineHrmSalesTargets $targets)
    {
        $actor = $request->user();
        abort_unless($actor->status === 'active' && $actor->allow_login && $actor->business?->is_active &&
            (string) $actor->id === $request->header('X-Offline-User') && (string) $actor->business_id === $request->header('X-Offline-Business'), 403);
        $input = $request->validate([
            'operationId' => 'required|uuid', 'type' => 'required|in:hrm-sales-target.save',
            'targetId' => 'required|integer|min:1', 'version' => 'required|string|size:64',
            'currency' => 'present|array:thousand_separator,decimal_separator',
            'currency.*' => 'nullable|string|max:4',
            'form' => 'required|array:edit_target,sales_amount_start,sales_amount_end,commission',
            'form.edit_target' => 'sometimes|array|max:200',
            'form.edit_target.*' => 'array:target_start,target_end,commission_percent',
            'form.edit_target.*.target_start' => 'required|string|max:191',
            'form.edit_target.*.target_end' => 'required|string|max:191',
            'form.edit_target.*.commission_percent' => 'required|string|max:191',
            'form.sales_amount_start' => 'present|array|max:200', 'form.sales_amount_end' => 'present|array|max:200', 'form.commission' => 'present|array|max:200',
            'form.sales_amount_start.*' => 'required|string|max:191', 'form.sales_amount_end.*' => 'required|string|max:191', 'form.commission.*' => 'required|string|max:191',
        ]);
        return response()->json($targets->synchronize($request, $input))->header('Cache-Control', 'private, no-store');
    }
}
