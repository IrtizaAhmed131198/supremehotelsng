<?php
namespace Modules\Hms\Services;

use App\{Business, Transaction, TransactionPayment, TransactionSellLine, Variation};
use App\Utils\TransactionUtil;
use Modules\Hms\Entities\HmsPhotographyBooking as Booking;

class PhotographyBilling
{
    public static function units($value): int {return PoolNativeBilling::units($value);}
    public static function decimal(int $value): string {return PoolNativeBilling::decimal($value);}

    public function service($business,$variation,$location)
    {
        return Variation::whereKey($variation)->whereHas('product',fn($q)=>$q->where('business_id',$business)
            ->where('enable_stock',0)->where('is_inactive',0)->whereIn('type',['single','variable'])
            ->whereHas('product_locations',fn($q)=>$q->where('business_locations.id',$location)))->with('product')->firstOrFail();
    }
    public function accounts($actor,$business){return app(PoolNativeBilling::class)->accounts($actor,$business);}

    public function balance(Booking $b,bool $locked=false): array
    {
        $fees=\Illuminate\Support\Facades\DB::table('hms_photography_fees')->where('business_id',$b->business_id)->where('booking_id',$b->id);if($locked)$fees->lockForUpdate();$fees=$fees->get();
        $gross=self::units($b->total)+(int)$fees->sum(fn($f)=>self::units($f->amount));$paid=$credited=$refunded=$billed=0;
        $expected=[];if($b->sale_id)$expected[$b->sale_id]=self::units($b->total);foreach($fees as $f)if($f->sale_id)$expected[$f->sale_id]=self::units($f->amount);
        $sales=Transaction::where('business_id',$b->business_id)->where('source','hms_photography')->where('type','sell')->whereIn('id',array_keys($expected));if($locked)$sales->lockForUpdate();$sales=$sales->get();
        abort_unless($sales->count()===count($expected),422,'Photography sale links require reconciliation.');
        foreach($sales as $sale){abort_unless($sale->status==='final' && (int)$sale->contact_id===(int)$b->contact_id && self::units($sale->final_total)===$expected[$sale->id] && (int)$sale->location_id===(int)$b->snapshot['lines'][0]['venue']['location_id'],422,'The linked Photography sale requires reconciliation.');$billed+=self::units($sale->final_total);}
        $credits=Transaction::where('business_id',$b->business_id)->where('source','hms_photography')->where('type','sell_return')->whereIn('return_parent_id',$sales->pluck('id'));if($locked)$credits->lockForUpdate();$credits=$credits->get();
        foreach($credits as $c)$credited+=self::units($c->final_total);
        $payments=TransactionPayment::where('business_id',$b->business_id)->whereIn('transaction_id',$sales->pluck('id')->merge($credits->pluck('id')));if($locked)$payments->lockForUpdate();$payments=$payments->get();
        foreach($payments as $p){$u=$p->is_return ? -self::units($p->amount) : self::units($p->amount);if($sales->contains('id',$p->transaction_id))$paid+=$u;else $refunded+=$u;}
        $void=in_array($b->status,['cancelled','rejected']);$net=$void ? max(0,$billed-$credited) : max(0,$gross-$credited);
        $due=max(0,$net-$paid+$refunded);$refundDue=max(0,$paid-$refunded-$net);
        $status=$refundDue>0 ? 'refund_due' : ($void ? ($refunded>0 ? 'refunded' : 'void_quote') : ($net===0 ? 'exempt' : ($due===0 ? 'paid' : ($paid>0 ? 'partial' : 'pending'))));
        return ['gross'=>$gross,'billed'=>$billed,'credited'=>$credited,'net'=>$net,'paid'=>$paid,'refunded'=>$refunded,'due'=>$due,'refund_due'=>$refundDue,'status'=>$status,'payments'=>$payments];
    }

    public function bill($actor,Booking $b,$venues,?object $fee=null): Transaction
    {
        abort_unless((int)Business::findOrFail($b->business_id)->currency_id===(int)$b->snapshot['currency']['id'],422,'Business currency changed. Reconcile the booking before billing.');
        $saleId=$fee ? $fee->sale_id : $b->sale_id;
        if($saleId)return Transaction::where('business_id',$b->business_id)->where('source','hms_photography')->lockForUpdate()->findOrFail($saleId);
        abort_unless($actor->can('sell.create'),403,'Native sale-create permission is required.');
        $lines=[];$base=$tax=0;$location=(int)$b->snapshot['lines'][0]['venue']['location_id'];
        $contract=$fee ? json_decode($fee->snapshot,true) : $b->snapshot;$amount=$fee ? $fee->amount : $b->total;
        foreach($contract['lines'] as $line){
            $venue=$venues->firstWhere('id',$line['venue']['id']);
            abort_unless($venue && (int)$venue->location_id===$location && $venue->service_variation_id,422,'Configure a non-stock Photography service product for each venue before collecting payment.');
            $variation=$this->service($b->business_id,$venue->service_variation_id,$location);
            $net=self::units($line['base'])+self::units($line['extras'])-self::units($line['waiver'])+self::units($line['service']);
            $base+=$net;$tax+=self::units($line['tax']);
            $lines[]=[$line,$variation,$net];
        }
        abort_unless($base+$tax===self::units($amount),422,'Photography quote totals require reconciliation.');
        return app(PhotographyPosting::class)->run(function()use($actor,$b,$lines,$base,$tax,$location,$fee,$amount){
            $util=app(TransactionUtil::class);
            $sale=Transaction::create(['business_id'=>$b->business_id,'location_id'=>$location,'contact_id'=>$b->contact_id,
                'type'=>'sell','status'=>'final','is_suspend'=>0,'is_direct_sale'=>1,'invoice_no'=>$util->getInvoiceNumber($b->business_id,'final',$location),
                // Native POS subtotal includes line taxes; header tax is additional
                // order tax. Each venue's snapshotted tax belongs on its sell line.
                'source'=>'hms_photography','transaction_date'=>now(),'created_by'=>$actor->id,'total_before_tax'=>$amount,
                'tax_id'=>null,'tax_amount'=>0,'discount_type'=>'fixed','discount_amount'=>0,'final_total'=>$amount,
                'payment_status'=>'due','rp_earned'=>0,'additional_notes'=>$b->reference.' · '.$b->snapshot['category']['name']]);
            foreach($lines as [$line,$v,$net])TransactionSellLine::create(['transaction_id'=>$sale->id,'product_id'=>$v->product_id,'variation_id'=>$v->id,
                'quantity'=>1,'unit_price_before_discount'=>self::decimal($net),'unit_price'=>self::decimal($net),
                'unit_price_inc_tax'=>$line['total'],'item_tax'=>$line['tax'],'tax_id'=>$line['rate']['config']['tax_id'] ?? null,
                'quantity_returned'=>0,'sell_line_note'=>$b->reference.' · '.$line['venue']['name'].' · '.$line['rate']['name']]);
            if($fee)\Illuminate\Support\Facades\DB::table('hms_photography_fees')->where('id',$fee->id)->update(['sale_id'=>$sale->id,'updated_at'=>now()]);else{$b->sale_id=$sale->id;$b->save();}
            event(new \App\Events\SellCreatedOrModified($sale));return $sale;
        });
    }

    public function payment($actor,Transaction $sale,array $v,string $amount,bool $refund=false): TransactionPayment
    {
        abort_unless($actor->can('sell.payments'),403,'Native sales-payment permission is required.');
        $util=app(TransactionUtil::class);$methods=$util->payment_types($sale->location_id,false,$sale->business_id);unset($methods['advance']);
        abort_unless($refund || isset($methods[$v['method']]),422,'Choose an available native payment method.');
        if(!empty($v['account_id']))$this->accounts($actor,$sale->business_id)->lockForUpdate()->findOrFail($v['account_id']);
        return app(PhotographyPosting::class)->run(function()use($actor,$sale,$v,$amount,$util){
            $count=$util->setAndGetReferenceCount('sell_payment',$sale->business_id);
            $data=['business_id'=>$sale->business_id,'transaction_id'=>$sale->id,'amount'=>$amount,'method'=>$v['method'],
                'is_return'=>0,'paid_on'=>now(),'created_by'=>$actor->id,'payment_for'=>$sale->contact_id,
                'account_id'=>($v['account_id'] ?? null) ?: null,'note'=>$v['reason'],
                'payment_ref_no'=>$util->generateReferenceNumber('sell_payment',$count,$sale->business_id)];
            $p=TransactionPayment::create($data);event(new \App\Events\TransactionPaymentAdded($p,$data+['transaction_type'=>$sale->type]));
            $util->updatePaymentStatus($sale->id);return $p;
        });
    }
}
