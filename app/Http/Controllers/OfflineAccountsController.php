<?php
namespace App\Http\Controllers;
use App\Services\OfflineAccounts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
class OfflineAccountsController extends Controller { public function sync(Request $request,OfflineAccounts $accounts){$u=$request->user();abort_unless($u->status==='active'&&$u->business?->is_active&&$u->can('account.access')&&(string)$u->id===$request->header('X-Offline-User')&&(string)$u->business_id===$request->header('X-Offline-Business'),403);$input=$request->validate(['operationId'=>'required|uuid','type'=>['required',Rule::in(['account.create','account.update','account.transfer','account.deposit','account.close'])],'form'=>'required|array|max:50','targetId'=>'nullable|integer','version'=>'nullable|size:64']);return response()->json($accounts->sync($u,$input))->header('Cache-Control','private, no-store');}}
