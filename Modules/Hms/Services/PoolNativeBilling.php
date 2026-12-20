<?php
namespace Modules\Hms\Services;

use App\{Account, Business, Product, Transaction, TransactionPayment, TransactionSellLine, Variation};
use App\Events\TransactionPaymentAdded;
use App\Utils\TransactionUtil;
use Modules\Hms\Entities\HmsPoolBooking as Booking;

/** Canonical native sell/sell_return/payment records; Pool has no parallel money ledger. */
class PoolNativeBilling
{
    public static function units($value): int
    {
        $p=explode('.',(string)$value,2);return (int)$p[0]*10000+(int)str_pad($p[1]??'',4,'0');
    }
    public static function decimal(int $units): string {return sprintf('%d.%04d',intdiv($units,10000),$units%10000);}

    public function status(Booking $b,array $money): string
    {
        if(!$b->sale_id && $b->status==='cancelled')return 'void_quote';
        if($money['refund_due']>0)return 'refund_due';
        if($money['due']>0)return $money['paid']>0?'partial':'pending';
        return $b->credit_id?($money['refunded']>0?'refunded':'credited'):(self::units($b->total)===0?'complimentary':'paid');
    }

    public function accounts($actor,$business)
    {
        $q=Account::where('business_id',$business)->where('is_closed',0);
        $locations=$actor->permitted_locations($business);
        if($locations!=='all'){
            $ids=[];foreach(\App\BusinessLocation::where('business_id',$business)->whereIn('id',$locations)->get() as $location)
                foreach(json_decode($location->default_payment_accounts?:'[]',true) as $setting)if(!empty($setting['is_enabled']) && !empty($setting['account']))$ids[]=$setting['account'];
            $q->whereIn('id',array_unique($ids));
        }
        return $q;
    }

    public function service($business,$variation,$location)
    {
        return Variation::where('id',$variation)->whereHas('product',fn($q)=>$q->where('business_id',$business)->where('enable_stock',0)->where('is_inactive',0)
            ->whereIn('type',['single','variable'])->whereHas('product_locations',fn($q)=>$q->where('business_locations.id',$location)))->with('product')->firstOrFail();
    }

    public function balance(Booking $booking,bool $lock=false): array
    {
        $gross=self::units($booking->total);$paid=$credited=$refunded=0;$payments=collect();
        if($booking->sale_id){
            $tx=Transaction::where('business_id',$booking->business_id)->where('source','hms_pool')->where('type','sell');if($lock)$tx->lockForUpdate();$sale=$tx->findOrFail($booking->sale_id);
            abort_unless(self::units($sale->final_total)===$gross && (int)$sale->contact_id===(int)$booking->contact_id && $sale->status==='final',422,'The linked Pool sale requires reconciliation.');
            $returns=Transaction::where('business_id',$booking->business_id)->where('type','sell_return')->where('return_parent_id',$sale->id);if($lock)$returns->lockForUpdate();$returns=$returns->get();
            foreach($returns as $r)$credited+=self::units($r->final_total);
            $q=TransactionPayment::whereIn('transaction_id',[$sale->id,...$returns->pluck('id')->all()]);if($lock)$q->lockForUpdate();$payments=$q->orderBy('id')->get();
            foreach($payments as $p){$u=self::units($p->amount);if((int)$p->transaction_id===(int)$sale->id)$paid+=$p->is_return ? -$u : $u;else $refunded+=$p->is_return ? -$u : $u;}
        }
        return ['gross'=>$gross,'paid'=>$paid,'credited'=>$credited,'refunded'=>$refunded,'due'=>(!$booking->sale_id && $booking->status==='cancelled')?0:max(0,$gross-$credited-$paid+$refunded),'refund_due'=>max(0,$paid-$refunded-($gross-$credited)), 'payments'=>$payments];
    }

    public function bill($actor,$facility,Booking $b,?int $roomId=null): Transaction
    {
        if($b->sale_id)return Transaction::where('business_id',$b->business_id)->where('source','hms_pool')->findOrFail($b->sale_id);
        abort_unless($actor->can('sell.create'),403,'Native sale-create permission is required.');
        abort_unless($facility->service_variation_id,422,'Select an existing non-stock service variation in Pool settings first.');
        abort_unless((int)$facility->location_id===(int)$b->snapshot['facility']['location_id'],422,'Reconcile the original accounting location before billing.');
        $v=$this->service($b->business_id,$facility->service_variation_id,$facility->location_id);
        $business=Business::findOrFail($b->business_id);abort_unless((int)$business->currency_id===(int)$b->snapshot['currency']['id'],422,'The business currency changed; reconcile this reservation before billing.');
        $link=[];if($roomId){abort_unless($b->stay_id,422,'An active in-house stay is required.');$link=app(\App\Services\GuestFolio::class)->link($actor,['hms_booking_id'=>$b->stay_id,'contact_id'=>$b->contact_id,'hms_room_id'=>$roomId]);}
        return app(PoolPosting::class)->run(function()use($actor,$facility,$b,$v,$link){
            $util=app(TransactionUtil::class);$base=self::decimal(self::units($b->snapshot['base'])+self::units($b->snapshot['service']));
            $sale=Transaction::create($link+['business_id'=>$b->business_id,'location_id'=>$facility->location_id,'type'=>'sell','status'=>'final','is_suspend'=>0,'is_direct_sale'=>1,
                'contact_id'=>$b->contact_id,'invoice_no'=>$util->getInvoiceNumber($b->business_id,'final',$facility->location_id),'source'=>'hms_pool','transaction_date'=>now(),
                'total_before_tax'=>$base,'tax_id'=>$b->snapshot['tax']['id']??null,'tax_amount'=>$b->snapshot['tax_amount'],'discount_type'=>'fixed','discount_amount'=>0,
                'final_total'=>$b->total,'payment_status'=>'due','created_by'=>$actor->id,'additional_notes'=>$b->reference.' · '.$b->snapshot['rate']['name'],'rp_earned'=>0]);
            TransactionSellLine::create(['transaction_id'=>$sale->id,'product_id'=>$v->product_id,'variation_id'=>$v->id,'quantity'=>1,'unit_price_before_discount'=>$base,'unit_price'=>$base,'unit_price_inc_tax'=>$base,
                'item_tax'=>0,'tax_id'=>null,'quantity_returned'=>0,'sell_line_note'=>$b->reference.' · Base '.$b->snapshot['base'].' + service '.$b->snapshot['service']]);
            $b->sale_id=$sale->id;$b->save();
            // Use the installed Accounting module's ordinary sale mapping listener.
            event(new \App\Events\SellCreatedOrModified($sale));
            return $sale;
        });
    }

    public function payment($actor,Transaction $sale,array $input,string $amount): TransactionPayment
    {
        abort_unless($actor->can('sell.payments'),403,'Native sales-payment permission is required.');
        $util=app(TransactionUtil::class);$methods=$util->payment_types($sale->location_id,false,$sale->business_id);unset($methods['advance']);
        abort_unless(isset($methods[$input['method']]),422,'Choose an available payment method.');
        if(!empty($input['account_id']))$this->accounts($actor,$sale->business_id)->findOrFail($input['account_id']);
        return app(PoolPosting::class)->run(function()use($actor,$sale,$input,$amount,$util){
            $count=$util->setAndGetReferenceCount('sell_payment',$sale->business_id);
            $data=['business_id'=>$sale->business_id,'transaction_id'=>$sale->id,'amount'=>$amount,'method'=>$input['method'],'is_return'=>0,'paid_on'=>now(),
                'created_by'=>$actor->id,'payment_for'=>$sale->contact_id,'account_id'=>($input['account_id']??null)?:null,'note'=>$input['reason'],
                'payment_ref_no'=>$util->generateReferenceNumber('sell_payment',$count,$sale->business_id)];
            $p=TransactionPayment::create($data);event(new TransactionPaymentAdded($p,$data+['transaction_type'=>$sale->type]));$util->updatePaymentStatus($sale->id);return $p;
        });
    }

    public function chargeStay($actor,$facility,Booking $b,int $roomId): Transaction
    {
        abort_unless($b->stay_id,422,'An active in-house stay is required.');
        if(!$b->sale_id)return $this->bill($actor,$facility,$b,$roomId);
        abort_unless($actor->can('sell.create'),403,'Native sale-create permission is required.');
        $sale=Transaction::where('business_id',$b->business_id)->where('source','hms_pool')->lockForUpdate()->findOrFail($b->sale_id);
        abort_if($sale->hms_booking_id,422,'This service sale is already linked to a guest account.');
        $link=app(\App\Services\GuestFolio::class)->link($actor,['hms_booking_id'=>$b->stay_id,'contact_id'=>$b->contact_id,'hms_room_id'=>$roomId]);
        return app(PoolPosting::class)->run(function()use($sale,$link){$sale->fill($link);$sale->save();return $sale;});
    }

    public function credit($actor,Booking $b,string $reason): Transaction
    {
        abort_unless($b->sale_id && !$b->credit_id,422,'A new full credit requires an existing Pool sale.');
        abort_unless($actor->can('access_sell_return'),403,'Native sale-return permission is required.');
        return app(PoolPosting::class)->run(function()use($actor,$b,$reason){
            $sale=Transaction::where('business_id',$b->business_id)->lockForUpdate()->findOrFail($b->sale_id);$util=app(TransactionUtil::class);
            $count=$util->setAndGetReferenceCount('sell_return',$b->business_id);
            $credit=Transaction::create(['business_id'=>$b->business_id,'location_id'=>$sale->location_id,'contact_id'=>$b->contact_id,'type'=>'sell_return','status'=>'final','source'=>'hms_pool',
                'invoice_no'=>$util->generateReferenceNumber('sell_return',$count,$b->business_id),'return_parent_id'=>$sale->id,'transaction_date'=>now(),'created_by'=>$actor->id,
                'total_before_tax'=>$sale->total_before_tax,'tax_id'=>$sale->tax_id,'tax_amount'=>$sale->tax_amount,'final_total'=>$sale->final_total,'discount_type'=>'fixed','discount_amount'=>0,'payment_status'=>'due','additional_notes'=>$reason.' · '.$b->reference]);
            foreach($sale->sell_lines as $line){$line->quantity_returned=$line->quantity;$line->save();}
            $b->credit_id=$credit->id;$b->save();
            $this->reverseAccounting($actor,$sale->id,null,$credit->id,null,(string)$credit->final_total,'sell_return');
            return $credit;
        });
    }

    public function reverseAccounting($actor,?int $originalSale,?int $originalPayment,?int $credit,?int $refund,string $amount,string $type): void
    {
        // Accounting has sale/payment mappings but no native sell-return listener.
        // Reverse the actual original mappings; never guess ledger account IDs.
        if(!\Illuminate\Support\Facades\Schema::hasTable('accounting_accounts_transactions'))return;
        $maps=\Modules\Accounting\Entities\AccountingAccountsTransaction::where('transaction_id',$originalSale)->where('transaction_payment_id',$originalPayment)
            ->whereIn('map_type',['payment_account','deposit_to'])->lockForUpdate()->get();
        if($maps->isEmpty())return;
        abort_unless($maps->count()===2 && $maps->pluck('map_type')->unique()->count()===2,422,'Reconcile the original Accounting mapping before reversing this charge.');
        $original=$originalSale ? Transaction::where('business_id',$actor->business_id)->findOrFail($originalSale)->final_total : TransactionPayment::where('business_id',$actor->business_id)->findOrFail($originalPayment)->amount;
        abort_unless($maps->pluck('type')->sort()->values()->all()===['credit','debit'] && $maps->every(fn($map)=>self::units($map->amount)===self::units($original)),422,'The original Accounting amounts need reconciliation before reversal.');
        $ids=$maps->pluck('accounting_account_id')->unique();
        abort_unless(\Modules\Accounting\Entities\AccountingAccount::where('business_id',$actor->business_id)->whereIn('id',$ids)->count()===$ids->count(),422,'The original Accounting mapping does not belong to this business.');
        foreach($maps as $map)\Modules\Accounting\Entities\AccountingAccountsTransaction::updateOrCreateMapTransaction([
            'transaction_id'=>$credit,'transaction_payment_id'=>$refund,'accounting_account_id'=>$map->accounting_account_id,'map_type'=>$map->map_type,
            'amount'=>$amount,'type'=>$map->type==='debit'?'credit':'debit','sub_type'=>$type,'created_by'=>$actor->id,'operation_date'=>now(),
        ]);
    }

    public function folioPayment($actor,Transaction $sale,callable $work)
    {
        if($sale->source!=='hms_pool')return $work();
        $s=app(PoolService::class);$s->authorize($actor,$sale->business_id,'hms.pool_collect');
        $b=Booking::where('business_id',$sale->business_id)->where('sale_id',$sale->id)->firstOrFail();
        $s->facilities($actor,$sale->business_id)->findOrFail($b->facility_id);$s->contacts($actor,$sale->business_id)->whereKey($b->contact_id)->firstOrFail();
        abort_unless(in_array($b->status,['reserved','completed','no_show']) || ($b->status==='cancelled' && !$b->credit_id),422,'Cancelled Pool credits must be reconciled in Pool billing.');
        return app(PoolPosting::class)->run($work);
    }
}
