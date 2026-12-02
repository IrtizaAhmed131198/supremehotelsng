<?php
namespace App\Services;
use App\{Account,AccountTransaction,Business,BusinessLocation,CashRegister,Contact,ExpenseCategory,OfflineOperation,TaxRate,Transaction,User};
use App\Http\Controllers\{ExpenseController,TransactionPaymentController};
use App\Utils\{ModuleUtil,TransactionUtil};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class OfflineExpenses
{
    public static function permissions($actor):array
    {
        $enabled=in_array('expenses',session('business.enabled_modules',[]));
        return ['view'=>$enabled&&($actor->can('all_expense.access')||$actor->can('view_own_expense')||$actor->can('expense.add')),'create'=>$enabled&&$actor->can('expense.add'),'update'=>$enabled&&$actor->can('expense.edit'),'delete'=>$enabled&&$actor->can('expense.delete'),'payment'=>$enabled&&($actor->can('all_expense.access')||$actor->can('view_own_expense')||$actor->can('purchase.payments')||$actor->can('sell.payments')||$actor->can('hms.add_booking_payment'))];
    }
    public static function modules($actor):array
    {
        return self::permissions($actor)['view']?['expenses'=>['path'=>'expenses','controller'=>ExpenseController::class,'collection'=>'expense-records','meta'=>'offline_meta','params'=>[],'expenseData'=>true]]:[];
    }
    public static function scope($actor)
    {
        $query=Transaction::where('business_id',$actor->business_id)->whereIn('type',['expense','expense_refund']);
        if($actor->permitted_locations()!=='all')$query->whereIn('location_id',$actor->permitted_locations());
        if(!$actor->can('all_expense.access')&&!app(ModuleUtil::class)->is_admin($actor,$actor->business_id))$query->where(fn($q)=>$q->where('created_by',$actor->id)->orWhere('expense_for',$actor->id));
        return $query;
    }
    public static function record(Transaction $expense):array
    {
        $util=app(TransactionUtil::class);$payments=$expense->payment_lines()->orderBy('id')->get();
        $form=$expense->only(['location_id','ref_no','expense_category_id','expense_sub_category_id','expense_for','contact_id','tax_id','additional_notes','recur_interval','recur_interval_type','recur_repetitions','subscription_repeat_on']);
        if (empty($form['subscription_repeat_on'])) $form['subscription_repeat_on']=null;
        $form['is_recurring']=(int)$expense->is_recurring;$form['is_refund']=$expense->type==='expense_refund'?1:0;$form['transaction_date']=$util->format_date($expense->transaction_date,true);$form['final_total']=$util->num_f($expense->final_total);
        return $expense->only(['id','location_id','created_by','expense_category_id','expense_sub_category_id','expense_for','contact_id','tax_id','additional_notes','transaction_date','ref_no','type','final_total','payment_status','is_recurring','document'])+[
            'form'=>$form,'location_name'=>$expense->location?->name,'category'=>ExpenseCategory::find($expense->expense_category_id)?->name,'sub_category'=>ExpenseCategory::find($expense->expense_sub_category_id)?->name,
            'expense_for_name'=>User::find($expense->expense_for)?->user_full_name,'added_by'=>User::find($expense->created_by)?->user_full_name,'contact_name'=>Contact::find($expense->contact_id)?->name,
            'tax'=>TaxRate::find($expense->tax_id)?->name,'amount_paid'=>$payments->sum('amount'),'payment_due'=>$expense->final_total-$payments->sum('amount'),'type_label'=>$expense->type==='expense_refund'?__('lang_v1.expense_refund'):__('lang_v1.expense'),'payments'=>$payments->map(fn($row)=>$row->only(['id','amount','method','account_id','paid_on','payment_ref_no','note','card_transaction_number','cheque_number','bank_account_number','transaction_no']))->all(),
            'version'=>hash('sha256',json_encode(Arr::sortRecursive([$expense->getAttributes(),$payments->map->getAttributes()->all(),$expense->cash_register_payments()->orderBy('id')->get()->map->getAttributes()->all(),
                AccountTransaction::where('transaction_id',$expense->id)->orderBy('id')->get()->map->getAttributes()->all(),Transaction::where('business_id',$expense->business_id)->where('recur_parent_id',$expense->id)->orderBy('id')->get(['id','updated_at'])->toArray()]),JSON_THROW_ON_ERROR))];
    }
    public static function templates(Request $request):array
    {
        $actor=$request->user();$workspace=app(OfflineWorkspace::class);$permissions=self::permissions($actor);
        $edit=$permissions['update']?$workspace->sanitize($workspace->read($request,['path'=>'expenses/987654321/edit','controller'=>ExpenseController::class,'params'=>[]],'edit',[0])):'';
        $payment='';if($permissions['payment']){
            $transaction=new Transaction(['type'=>'expense','ref_no'=>'','final_total'=>0]);$transaction->id=987654321;$transaction->setRelation('contact',null);$transaction->setRelation('location',null);
            $payment_line=new \App\TransactionPayment(['amount'=>0,'method'=>'cash','paid_on'=>now()]);$payment_types=app(TransactionUtil::class)->payment_types(null,false,$actor->business_id);$amount_formated='0';$accounts=app(ModuleUtil::class)->accountsDropdown($actor->business_id,true,false,true);
            $payment=$workspace->sanitize(view('transaction_payment.payment_row',compact('transaction','payment_line','payment_types','amount_formated','accounts'))->render());
        }
        return ['permissions'=>$permissions,'allowedLocations'=>$actor->permitted_locations(),'edit'=>$edit,
            'payment'=>$payment,'paymentLabels'=>app(TransactionUtil::class)->payment_types(null,false,$actor->business_id),'paymentDefaults'=>BusinessLocation::where('business_id',$actor->business_id)->pluck('default_payment_accounts','id')->all(),'paymentView'=>view('expense.partials.payments',['record'=>[]])->render(),
            'categories'=>ExpenseCategory::where('business_id',$actor->business_id)->get(['id','name','parent_id'])->toArray(),
            'contacts'=>Contact::where('business_id',$actor->business_id)->pluck('name','id')->all(),'users'=>User::where('business_id',$actor->business_id)->get()->mapWithKeys(fn($user)=>[$user->id=>$user->user_full_name])->all(),
            'methods'=>OfflinePurchases::paymentMethods($actor),'detail'=>view('expense.partials.details',['record'=>['ref_no'=>'Pending sync','payments'=>[]]])->render()];
    }
    public static function batch(Request $request,int $start):array
    {
        $query=self::scope($request->user());$count=(clone $query)->count();$rows=[];
        foreach($query->orderBy('id')->offset($start)->limit(20)->get() as $expense)$rows[]=['offline_meta'=>self::record($expense)];
        return ['data'=>$rows,'recordsFiltered'=>$count];
    }
    public function validateForm($actor,array $form,?Transaction $existing):array
    {
        validator($form,['location_id'=>'required|integer','transaction_date'=>'required|string|max:64','final_total'=>'required','ref_no'=>'nullable|string|max:191','additional_notes'=>'nullable|string|max:5000',
            'expense_category_id'=>'nullable|integer','expense_sub_category_id'=>'nullable|integer','expense_for'=>'nullable|integer','contact_id'=>'nullable|integer','tax_id'=>'nullable|integer',
            'payment'=>'sometimes|array|max:30','payment.*'=>'array','payment.*.amount'=>'required','payment.*.method'=>'required|string','payment.*.account_id'=>'nullable|integer',
            'payment.*.note'=>'nullable|string|max:5000','payment.*.paid_on'=>'nullable|string|max:64','payment.*.denominations'=>'sometimes|array|max:50','payment.*.denominations.*'=>'nullable|integer|min:0',
            'is_recurring'=>'sometimes|boolean','is_refund'=>'sometimes|boolean','recur_interval'=>'nullable|integer|min:0|max:10000','recur_interval_type'=>'nullable|in:days,months,years','recur_repetitions'=>'nullable|integer|min:0|max:100000','subscription_repeat_on'=>'nullable|integer|min:1|max:31'])->validate();
        abort_unless(BusinessLocation::where('business_id',$actor->business_id)->active()->whereKey($form['location_id'])->exists(),422,'Select an active business location.');
        abort_unless($actor->permitted_locations()==='all'||in_array($form['location_id'],$actor->permitted_locations()),403,'This location is not assigned.');
        foreach(['expense_category_id'=>ExpenseCategory::class,'expense_sub_category_id'=>ExpenseCategory::class,'expense_for'=>User::class,'contact_id'=>Contact::class,'tax_id'=>TaxRate::class]as $key=>$model)if(!empty($form[$key]))abort_unless($model::where('business_id',$actor->business_id)->whereKey($form[$key])->exists(),422,'Select an available expense option.');
        if(!empty($form['expense_category_id']))abort_unless(ExpenseCategory::whereKey($form['expense_category_id'])->whereNull('parent_id')->exists(),422,'Select a parent expense category.');
        if(!empty($form['expense_sub_category_id']))abort_unless(!empty($form['expense_category_id'])&&ExpenseCategory::whereKey($form['expense_sub_category_id'])->where('parent_id',$form['expense_category_id'])->exists(),422,'This subcategory does not belong to the selected category.');
        $util=app(TransactionUtil::class);abort_unless(is_scalar($form['final_total']),422);$total=$util->num_uf($form['final_total']);abort_unless(is_finite((float)$total)&&$total>0&&$total<=999999999,422,'Enter a positive expense amount.');
        abort_if(!empty($form['document']),422,'Upload expense documents while connected.');
        if(!empty($form['is_recurring'])){abort_unless(!empty($form['recur_interval'])&&!empty($form['recur_interval_type']),422,'Complete the recurring expense interval.');abort_if(!empty($form['is_refund'])||$existing?->type==='expense_refund',422,'Refunds cannot create recurring expenses.');}else unset($form['is_recurring']);
        if(!empty($form['ref_no']))abort_if(Transaction::where('business_id',$actor->business_id)->whereIn('type',['expense','expense_refund'])->where('ref_no',$form['ref_no'])->when($existing,fn($q)=>$q->where('id','!=',$existing->id))->exists(),422,'This expense reference is already in use.');
        $paid=0;$payments=[];
        foreach($form['payment']??[]as $payment){
            foreach(['card_number','card_security','card_month','card_year','card_holder_name']as $secret)abort_if(!empty($payment[$secret]),422,'Card credentials cannot be stored offline. Use a payment reference.');
            abort_if(!empty($payment['payment_id'])||!empty($payment['is_return']),422,'Existing payments are managed separately.');abort_unless(is_scalar($payment['amount']),422);$amount=$util->num_uf($payment['amount']);abort_unless(is_finite((float)$amount)&&$amount>=0&&$amount<=999999999,422,'Enter valid payment amounts.');
            if($amount==0)continue;abort_if($existing,422,'Existing expense payments are managed separately.');abort_unless($payment['method']!=='advance'&&array_key_exists($payment['method'],$util->payment_types($form['location_id'],false,$actor->business_id)),422,'Select an available expense payment method.');
            if(!empty($payment['account_id']))abort_unless(Account::where('business_id',$actor->business_id)->where('is_closed',0)->whereKey($payment['account_id'])->exists(),422,'Select an open business account.');
            $paid+=$amount;$payments[]=Arr::only($payment,array_merge(['amount','method','account_id','note','paid_on','card_type','card_transaction_number','bank_account_number','cheque_number','denominations'],array_map(fn($i)=>'transaction_no_'.$i,range(1,7))));
        }
        if($existing){$paid=(float)$existing->payment_lines->sum('amount');if($paid>0)abort_if((int)$form['location_id']!==(int)$existing->location_id||(int)($form['contact_id']??0)!==(int)$existing->contact_id,409,'Keep the original location and payee of a paid expense.');unset($form['payment'],$form['is_refund']);}else $form['payment']=$payments;
        abort_if($paid>$total+0.0001,422,'Expense payments cannot exceed the expense amount.');
        return Arr::only($form,['location_id','transaction_date','final_total','ref_no','additional_notes','expense_category_id','expense_sub_category_id','expense_for','contact_id','tax_id','is_refund','is_recurring','recur_interval','recur_interval_type','recur_repetitions','subscription_repeat_on','payment']);
    }
    public function synchronize($actor,array $input):array
    {
        $action=explode('.',$input['type'])[1];abort_unless(self::permissions($actor)[$action],403);
        return DB::transaction(function()use($actor,$input,$action){
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();$fingerprint=hash('sha256',json_encode(Arr::sortRecursive($input),JSON_THROW_ON_ERROR));
            $old=OfflineOperation::where('business_id',$actor->business_id)->where('user_id',$actor->id)->where('operation_id',$input['operationId'])->first();if($old){abort_unless(hash_equals($old->fingerprint,$fingerprint),409,'This operation belongs to different data.');return $old->result;}
            abort_unless(app(ModuleUtil::class)->isSubscribed($actor->business_id),403);$expense=null;
            if($action!=='create'){
                $expense=self::scope($actor)->lockForUpdate()->findOrFail($input['targetId']);$record=self::record($expense);abort_unless(hash_equals($record['version'],$input['version']),409,'This expense or its payments changed on the server. Review the saved changes.');
                foreach($expense->cash_register_payments as $entry)abort_unless(CashRegister::whereKey($entry->cash_register_id)->where('business_id',$actor->business_id)->where('status','open')->lockForUpdate()->first(),409,'This expense belongs to a closed cash register. Review it online.');
            }
            if($action==='payment'){
                validator($input['form'],['payment'=>'required|array|min:1|max:30'])->validate();$remaining=(float)$expense->final_total-(float)$expense->payment_lines->sum('amount');abort_unless($remaining>0,422,'This expense is already paid.');
                $form=$this->validateForm($actor,['location_id'=>$expense->location_id,'transaction_date'=>app(TransactionUtil::class)->format_date($expense->transaction_date,true),'final_total'=>app(TransactionUtil::class)->num_f($remaining),'payment'=>$input['form']['payment']],null);
                abort_unless(count($form['payment'])===count($input['form']['payment']),422,'Enter positive payment amounts.');
                foreach($form['payment'] as $payment){abort_unless(!empty($payment['paid_on']),422,'Select the payment date.');$original=request();$nested=Request::create($original->root().'/payments','POST',$payment+['transaction_id'=>$expense->id],$original->cookies->all(),[],$original->server->all());$nested->setLaravelSession($original->session());$nested->setUserResolver(fn()=>$actor);$nested->headers->set('Content-Type','application/x-www-form-urlencoded');$nested->attributes->set('offline_expense_payment_sync',true);
                    OfflinePos::invoke($nested,fn()=>app(TransactionPaymentController::class)->store($nested));abort_unless($nested->attributes->get('offline_expense_payment_id'),422,'The payment was not accepted. Your saved payment remains on this device.');}
                $record=self::record(self::scope($actor)->findOrFail($expense->id));
            }else{
            $form=$action==='delete'?[]:$this->validateForm($actor,$input['form'],$expense);$original=request();$nested=Request::create($original->root().'/expenses'.($expense?'/'.$expense->id:''),$action==='delete'?'DELETE':'POST',$form,$original->cookies->all(),[],$original->server->all());
            $nested->setLaravelSession($original->session());$nested->setUserResolver(fn()=>$actor);$nested->headers->set('Content-Type','application/x-www-form-urlencoded');$nested->headers->remove('X-Requested-With');if($action==='delete')$nested->headers->set('X-Requested-With','XMLHttpRequest');$nested->attributes->set('offline_expense_sync',true);
            $response=OfflinePos::invoke($nested,function()use($action,$expense,$nested){$controller=app(ExpenseController::class);return $action==='create'?$controller->store($nested):($action==='update'?$controller->update($nested,$expense->id):$controller->destroy($expense->id));});
            if($action==='delete'){abort_unless(!empty($response['success'])&&!Transaction::whereKey($expense->id)->exists(),422,'The expense was not deleted.');$record=['id'=>$expense->id,'deleted'=>true];}
            else{$id=$nested->attributes->get('offline_expense_id');abort_unless($id,422,'The expense was not accepted. Your saved form remains on this device.');$record=self::record(self::scope($actor)->findOrFail($id));}
            }
            $result=['accepted'=>true,'operationId'=>$input['operationId'],'record'=>$record];OfflineOperation::create(['business_id'=>$actor->business_id,'user_id'=>$actor->id,'operation_id'=>$input['operationId'],'fingerprint'=>$fingerprint,'result'=>$result]);return $result;
        },3);
    }
}
