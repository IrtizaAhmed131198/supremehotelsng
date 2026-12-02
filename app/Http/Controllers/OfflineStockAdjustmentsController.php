<?php
namespace App\Http\Controllers;
use App\Services\OfflineStockAdjustments;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
class OfflineStockAdjustmentsController extends Controller
{
    public function synchronize(Request $request,OfflineStockAdjustments $adjustments)
    {
        $actor=$request->user();abort_unless($actor->status==='active'&&$actor->allow_login&&$actor->business?->is_active&&(string)$actor->id===$request->header('X-Offline-User')&&(string)$actor->business_id===$request->header('X-Offline-Business'),403);
        $input=$request->validate(['operationId'=>'required|uuid','type'=>['required',Rule::in(['adjustment.create','adjustment.delete'])],'form'=>'required_if:type,adjustment.create|array|max:100','targetId'=>'required_if:type,adjustment.delete|integer|min:1','version'=>'required_if:type,adjustment.delete|string|size:64']);
        return response()->json($adjustments->synchronize($actor,$input))->header('Cache-Control','private, no-store');
    }
}
