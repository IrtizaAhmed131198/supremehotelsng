<?php
namespace App\Http\Controllers;
use App\Services\OfflineExpenses;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
class OfflineExpensesController extends Controller
{
    public function synchronize(Request $request,OfflineExpenses $expenses)
    {
        $actor=$request->user();abort_unless($actor->status==='active'&&$actor->allow_login&&$actor->business?->is_active&&(string)$actor->id===$request->header('X-Offline-User')&&(string)$actor->business_id===$request->header('X-Offline-Business'),403);
        $input=$request->validate(['operationId'=>'required|uuid','type'=>['required',Rule::in(['expense.create','expense.update','expense.delete','expense.payment'])],'form'=>'required_unless:type,expense.delete|array|max:100','targetId'=>'required_unless:type,expense.create|nullable|integer|min:1','version'=>'required_unless:type,expense.create|nullable|string|size:64']);
        return response()->json($expenses->synchronize($actor,$input))->header('Cache-Control','private, no-store');
    }
}
