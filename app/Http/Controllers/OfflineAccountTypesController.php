<?php
namespace AppHttpControllers;
use AppServicesOfflineAccountTypes;
use IlluminateHttpRequest;
use IlluminateValidationRule;
class OfflineAccountTypesController extends Controller{public function sync(Request $request,OfflineAccountTypes $types){$u=$request->user();abort_unless($u->status==='active'&&$u->business?->is_active&&$u->can('account.access')&&(string)$u->id===$request->header('X-Offline-User')&&(string)$u->business_id===$request->header('X-Offline-Business'),403);$input=$request->validate(['operationId'=>'required|uuid','type'=>['required',Rule::in(['account_type.create','account_type.update','account_type.delete'])],'form'=>'nullable|array','targetId'=>'nullable|integer']);return response()->json($types->sync($u,$input))->header('Cache-Control','private, no-store');}}
