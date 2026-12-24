<?php
namespace Modules\Hms\Services;
use App\{Transaction,TransactionPayment};
use App\Utils\TransactionUtil;
use Illuminate\Support\Facades\DB;
use Modules\Hms\Entities\HmsPhotographyPermit as Permit;

class PhotographyRefunds
{
    public function cancel($actor,$b,array $v): array
    {
        abort_unless(in_array($b->status,['reserved','pending_approval']) && $b->starts_at>\Carbon\CarbonImmutable::now('UTC')->format('Y-m-d H:i:s')
            && !DB::table('hms_photography_sessions')->where('booking_id',$b->id)->exists(),422,'Cancellation is allowed only before the scheduled start and actual check-in.');
        $fees=DB::table('hms_photography_fees')->where('business_id',$b->business_id)->where('booking_id',$b->id)->lockForUpdate()->get();
        $sales=array_filter([$b->sale_id,...$fees->pluck('sale_id')->all()]);$credits=[];
        if($sales)abort_unless($actor->can('access_sell_return'),403,'Native sale-return permission is required.');
        foreach($sales as $id)$credits[$id]=app(PhotographyPosting::class)->run(function()use($actor,$b,$v,$id){
            $sale=Transaction::where('business_id',$b->business_id)->where('source','hms_photography')->lockForUpdate()->findOrFail($id);
            abort_if(Transaction::where('return_parent_id',$id)->exists(),422,'A credit already exists; reconcile before cancellation.');
            $util=app(TransactionUtil::class);$count=$util->setAndGetReferenceCount('sell_return',$b->business_id);
            $credit=Transaction::create(['business_id'=>$b->business_id,'location_id'=>$sale->location_id,'contact_id'=>$b->contact_id,
                'type'=>'sell_return','status'=>'final','source'=>'hms_photography','return_parent_id'=>$id,
                'invoice_no'=>$util->generateReferenceNumber('sell_return',$count,$b->business_id),'transaction_date'=>now(),'created_by'=>$actor->id,
                'total_before_tax'=>$sale->total_before_tax,'tax_id'=>$sale->tax_id,'tax_amount'=>$sale->tax_amount,'discount_type'=>'fixed','discount_amount'=>0,
                'final_total'=>$sale->final_total,'payment_status'=>'due','additional_notes'=>$b->reference.' · '.$v['reason']]);
            foreach($sale->sell_lines as $line){$line->quantity_returned=$line->quantity;$line->save();}
            app(PoolNativeBilling::class)->reverseAccounting($actor,$sale->id,null,$credit->id,null,(string)$credit->final_total,'sell_return');return $credit->id;
        });
        if($b->sale_id)$b->credit_id=$credits[$b->sale_id];
        foreach($fees as $f)if($f->sale_id)DB::table('hms_photography_fees')->where('id',$f->id)->update(['credit_id'=>$credits[$f->sale_id],'updated_at'=>now()]);
        $p=Permit::where('booking_id',$b->id)->lockForUpdate()->first();if($p){$p->state='revoked';$p->version++;$p->save();}
        $b->status='cancelled';return ['status'=>'cancelled','credits'=>$credits];
    }
    public function refund($actor,$b,array $v): array
    {
        abort_unless($b->status==='cancelled' && isset($v['original_payment_id'],$v['amount']),422,'Refund requires a cancelled/credited booking and original collection.');
        abort_unless($actor->can('access_sell_return'),403,'Native sale-return permission is required.');
        $billing=app(PhotographyBilling::class);$money=$billing->balance($b,true);$amount=PhotographyBilling::units($v['amount']);
        abort_unless($amount>0 && $amount<=$money['refund_due'],422,'Refund exceeds the refundable balance.');
        $sales=array_filter([$b->sale_id,...DB::table('hms_photography_fees')->where('booking_id',$b->id)->pluck('sale_id')->all()]);
        $original=TransactionPayment::where('business_id',$b->business_id)->whereIn('transaction_id',$sales)->where('is_return',0)->lockForUpdate()->findOrFail($v['original_payment_id']);
        $credit=Transaction::where('business_id',$b->business_id)->where('source','hms_photography')->where('type','sell_return')->where('return_parent_id',$original->transaction_id)->lockForUpdate()->firstOrFail();
        $previous=TransactionPayment::where('business_id',$b->business_id)->where('parent_id',$original->id)->lockForUpdate()->get()->sum(fn($p)=>PhotographyBilling::units($p->amount));
        abort_if($amount+$previous>PhotographyBilling::units($original->amount),422,'Refund exceeds this original receipt.');
        $p=$billing->payment($actor,$credit,array_replace($v,['method'=>$original->method,'account_id'=>$original->account_id]),PhotographyBilling::decimal($amount),true);
        app(PhotographyPosting::class)->run(function()use($p,$original){$p->parent_id=$original->id;$p->save();});
        app(PoolNativeBilling::class)->reverseAccounting($actor,null,$original->id,null,$p->id,PhotographyBilling::decimal($amount),'sell_return_payment');
        return ['payment_id'=>$p->id,'payment_ref'=>$p->payment_ref_no,'original_payment_id'=>$original->id,'sale_id'=>$credit->id,
            'amount'=>PhotographyBilling::decimal($amount),'method'=>$p->method,'refund'=>true];
    }
}
