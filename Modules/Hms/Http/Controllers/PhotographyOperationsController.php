<?php
namespace Modules\Hms\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Hms\Services\{PhotographyAccess,PhotographyWorkflow,PhotographyPermits};
use Modules\Hms\Entities\HmsPhotographyPermit as Permit;

class PhotographyOperationsController extends Controller
{
    private function context(Request $r): array {return [$r->user(),(int)$r->session()->get('user.business_id')];}
    private function page($view,array $data){return response()->view('hms::photography.'.$view,$data)->header('Cache-Control','no-store, private');}
    public function operate(Request $r,PhotographyWorkflow $s,$booking)
    {
        [$a,$b]=$this->context($r);
        $input=$r->all();if(isset($input['equipment']) && is_array($input['equipment']))$input['equipment']=array_values(array_filter($input['equipment'],fn($e)=>!is_array($e) || (string)($e['quantity'] ?? '')!=='0'));
        try{$result=$s->run($a,$b,$booking,$input);}
        catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){
            if(!in_array($e->getStatusCode(),[409,422]))throw $e;
            return redirect()->route('hms.photography.show',$booking)->withErrors(['photography'=>$e->getMessage()]);
        }
        if(isset($result['payment_id']))return redirect()->route('hms.photography.receipt',[$booking,$r->operation_id]);
        return redirect()->route('hms.photography.show',$booking)->with('status',['success'=>1,'msg'=>'Photography operation saved.']);
    }
    public function receipt(Request $r,PhotographyAccess $s,$booking,$operation)
    {
        [$a,$b]=$this->context($r);$booking=$s->bookings($a,$b)->findOrFail($booking);
        $record=DB::table('hms_photography_operations')->where('business_id',$b)->where('booking_id',$booking->id)->where('operation_id',$operation)->whereIn('action',['collect','refund','extend','reschedule'])->first();abort_unless($record,404);
        $s->authorize($a,$b,$record->action==='refund' ? 'hms.photography_refund' : 'hms.photography_collect');
        $result=json_decode($record->result,true);
        abort_unless(isset($result['payment_id'],$result['sale_id']),404);
        $sale=\App\Transaction::where('business_id',$b)->where('source','hms_photography')->findOrFail($result['sale_id']);
        $owned=array_filter([$booking->sale_id,$booking->credit_id,...DB::table('hms_photography_fees')->where('business_id',$b)->where('booking_id',$booking->id)->pluck('sale_id')->all(),...DB::table('hms_photography_fees')->where('business_id',$b)->where('booking_id',$booking->id)->pluck('credit_id')->all()]);abort_unless(in_array($sale->id,$owned),404);
        $payment=\App\TransactionPayment::where('business_id',$b)->where('transaction_id',$sale->id)->findOrFail($result['payment_id']);
        $contact=$s->contacts($a,$b)->whereKey($booking->contact_id)->firstOrFail();
        return $this->page('receipt',compact('booking','payment','sale','contact','record'));
    }
    public function permits(Request $r,PhotographyAccess $s)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_permit');
        $r->validate(['state'=>'nullable|in:active,suspended,revoked','reference'=>'nullable|string|max:60']);
        $q=Permit::where('business_id',$b)->whereIn('booking_id',$s->bookings($a,$b)->select('id'));
        if($r->filled('state'))$q->where('state',$r->state);
        if($r->filled('reference'))$q->where('reference',strtoupper(trim($r->reference)));
        $permits=$q->orderByDesc('id')->paginate(25)->withQueryString();return $this->page('permits',compact('permits'));
    }
    public function permit(Request $r,PhotographyAccess $s,$booking)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_permit');$booking=$s->bookings($a,$b)->findOrFail($booking);
        $permit=Permit::where('business_id',$b)->where('booking_id',$booking->id)->firstOrFail();
        $contact=$s->contacts($a,$b)->whereKey($booking->contact_id)->firstOrFail();return $this->page('permit',compact('booking','permit','contact'));
    }
    public function verify(Request $r,PhotographyPermits $s)
    {
        [$a,$b]=$this->context($r);$s->authorize($a,$b,'hms.photography_verify');$r->validate(['reference'=>'nullable|string|max:60']);$result=null;
        if($r->filled('reference'))try{$result=$s->verify($a,$b,$r->reference);}catch(\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e){$result=['status'=>'Not Found','message'=>'No accessible permit matches this reference.'];}
        return $this->page('verify',compact('result'));
    }
}
