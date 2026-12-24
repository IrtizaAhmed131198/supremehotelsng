<?php

namespace Modules\Hms\Services;

use Illuminate\Support\Facades\DB;

class PhotographyDashboard
{
    /** The caller supplies the already authorised, filtered booking cohort. */
    public function billed($bookings, int $business): array
    {
        $fees=DB::table('hms_photography_fees')->where('business_id',$business)->whereIn('booking_id',$bookings->pluck('id'))->get()->groupBy('booking_id');
        $expected=[];$owners=[];
        foreach($bookings as $booking){
            $links=[];
            if($booking->sale_id)$links[$booking->sale_id]=PhotographyBilling::units($booking->total);
            foreach($fees->get($booking->id,collect()) as $fee)if($fee->sale_id)$links[$fee->sale_id]=PhotographyBilling::units($fee->amount);
            foreach($links as $id=>$amount){
                abort_if(isset($owners[$id]),422,'Photography sale links require reconciliation.');
                $expected[$id]=$amount;$owners[$id]=$booking;
            }
        }
        $sales=DB::table('transactions')->where('business_id',$business)->where('source','hms_photography')->where('type','sell')->whereIn('id',array_keys($expected))->get();
        abort_unless($sales->count()===count($expected),422,'Photography sale links require reconciliation.');
        $credits=DB::table('transactions')->where('business_id',$business)->where('source','hms_photography')->where('type','sell_return')->whereIn('return_parent_id',$sales->pluck('id'))->get()->groupBy('return_parent_id');
        $totals=[];
        foreach($sales as $sale){
            $booking=$owners[$sale->id];$currency=$booking->snapshot['currency'];$key=(string)$currency['id'];
            abort_unless($sale->status==='final' && (int)$sale->contact_id===(int)$booking->contact_id && (int)$sale->location_id===(int)$booking->snapshot['lines'][0]['venue']['location_id'] && PhotographyBilling::units($sale->final_total)===$expected[$sale->id],422,'Photography sale links require reconciliation.');
            if(!isset($totals[$key]))$totals[$key]=['code'=>$currency['code'],'units'=>0];
            $credit=$credits->get($sale->id,collect())->sum(fn($row)=>PhotographyBilling::units($row->final_total));
            $totals[$key]['units']+=max(0,PhotographyBilling::units($sale->final_total)-$credit);
        }
        return $totals;
    }
}
