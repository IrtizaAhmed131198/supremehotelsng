<?php
namespace App\Services;

use App\{Business, BusinessLocation, OfflineOperation, PurchaseLine, Transaction, TransactionSellLinesPurchaseLines, Variation, VariationLocationDetails};
use App\Http\Controllers\StockAdjustmentController;
use App\Utils\{ModuleUtil, ProductUtil};
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class OfflineStockAdjustments
{
    public static function permissions($actor): array
    {
        $enabled = in_array('stock_adjustment', session('business.enabled_modules', []));
        return ['view'=>$enabled && ($actor->can('purchase.view') || $actor->can('view_own_purchase') || $actor->can('purchase.create')), 'create'=>$enabled && $actor->can('purchase.create'), 'delete'=>$enabled && $actor->can('purchase.delete')];
    }
    public static function modules($actor): array
    {
        if (!self::permissions($actor)['view']) return [];
        return ['stock-adjustments'=>['path'=>'stock-adjustments','controller'=>StockAdjustmentController::class,'collection'=>'adjustment-records','meta'=>'offline_meta','params'=>[],'adjustmentData'=>true],
            'stock-adjustments/products'=>['path'=>'stock-adjustments/products','controller'=>null,'collection'=>'adjustment-products','meta'=>'offline_meta','params'=>[],'dataOnly'=>true,'adjustmentData'=>true]];
    }
    public static function scope($actor)
    {
        $query=Transaction::where('business_id',$actor->business_id)->where('type','stock_adjustment');
        if (!$actor->can('purchase.view')) $query->where('created_by',$actor->id);
        if ($actor->permitted_locations() !== 'all') $query->whereIn('location_id',$actor->permitted_locations());
        return $query;
    }
    public static function record(Transaction $record): array
    {
        $lines=$record->stock_adjustment_lines()->with(['variation.product.unit'])->orderBy('id')->get();
        $mappings=TransactionSellLinesPurchaseLines::whereIn('stock_adjustment_line_id',$lines->pluck('id'))->orderBy('id')->get();
        return $record->only(['id','location_id','transaction_date','ref_no','adjustment_type','additional_notes','final_total','total_amount_recovered'])+[
            'location_name'=>$record->location?->name, 'added_by'=>\App\User::find($record->created_by)?->user_full_name,
            'lines'=>$lines->map(fn($line)=>['variation_id'=>$line->variation_id,'product_id'=>$line->product_id,'name'=>$line->variation?->product?->name.' '.$line->variation?->name.' ('.$line->variation?->sub_sku.')',
                'quantity'=>$line->quantity,'unit_price'=>$line->unit_price,'subtotal'=>$line->quantity*$line->unit_price])->all(),
            'version'=>hash('sha256',json_encode(Arr::sortRecursive([$record->getAttributes(),$lines->map->getAttributes()->all(),$mappings->map->getAttributes()->all()]),JSON_THROW_ON_ERROR))];
    }
    public static function templates($actor): array
    {
        $record=new Transaction(['ref_no'=>'Pending sync','transaction_date'=>now(),'adjustment_type'=>'normal','additional_notes'=>'','final_total'=>0,'total_amount_recovered'=>0]);
        $record->setRelation('business',$actor->business);$record->setRelation('location',new BusinessLocation(['name'=>'']));$record->setRelation('stock_adjustment_lines',collect());
        return ['permissions'=>self::permissions($actor),'allowedLocations'=>$actor->permitted_locations(),'viewPrices'=>$actor->can('view_purchase_price'),
            'types'=>['normal'=>__('stock_adjustment.normal'),'abnormal'=>__('stock_adjustment.abnormal')],
            'detail'=>app(OfflineWorkspace::class)->sanitize(view('stock_adjustment.show',['stock_adjustment'=>$record,'lot_n_exp_enabled'=>false,'activities'=>collect()])->render())];
    }
    public static function batch(Request $request,string $path,int $start): array
    {
        if ($path==='stock-adjustments/products') return OfflineStockTransfers::batch($request,$path,$start);
        $query=self::scope($request->user());$count=(clone $query)->count();$rows=[];
        foreach($query->orderBy('id')->offset($start)->limit(20)->get() as $adjustment){
            $record=self::record($adjustment);
            if($request->user()->can('purchase.view'))$record['detail_html']=OfflinePosData::read($request,StockAdjustmentController::class,'show',[$adjustment->id]);
            $rows[]=['offline_meta'=>$record];
        }
        return ['data'=>$rows,'recordsFiltered'=>$count];
    }
    public function validateForm($actor,array $form): array
    {
        validator($form,['location_id'=>'required|integer','transaction_date'=>'required|string|max:64','adjustment_type'=>'required|in:normal,abnormal','ref_no'=>'nullable|string|max:191',
            'additional_notes'=>'nullable|string|max:5000','products'=>'required|array|min:1|max:200','products.*.product_id'=>'required|integer','products.*.variation_id'=>'required|integer',
            'products.*.quantity'=>'required','products.*.unit_price'=>'required'])->validate();
        abort_unless(BusinessLocation::where('business_id',$actor->business_id)->active()->whereKey($form['location_id'])->exists(),422,'Select an active business location.');
        abort_unless($actor->permitted_locations()==='all'||in_array($form['location_id'],$actor->permitted_locations()),403,'This location is not assigned to you.');
        $util=app(ProductUtil::class);$needs=[];$lots=[];$total=0;
        foreach($form['products'] as &$line){
            $variation=Variation::whereKey($line['variation_id'])->where('product_id',$line['product_id'])->whereHas('product',fn($q)=>$q->where('business_id',$actor->business_id)->where('is_inactive',0)->where('enable_stock',1)->ForLocation($form['location_id']))->with('product.unit')->firstOrFail();
            abort_if(!empty($line['stock_adjustment_line_id'])||!empty($line['transaction_sell_lines_id'])||!empty($line['sub_unit_id']),422,'Use new adjustment lines in the product base unit.');
            foreach(['quantity','unit_price'] as $field)abort_unless(is_scalar($line[$field]),422,'Enter valid product amounts.');
            $quantity=$util->num_uf($line['quantity']);$price=$util->num_uf($line['unit_price']);
            abort_unless(is_finite((float)$quantity)&&$quantity>0&&$quantity<=999999999&&is_finite((float)$price)&&$price>=0&&$price<=999999999,422,'Enter valid positive quantities and non-negative prices.');
            abort_if(!$variation->product->unit->allow_decimal&&floor($quantity)!=$quantity,422,'This unit requires a whole-number quantity.');
            $needs[$variation->id]=($needs[$variation->id]??0)+$quantity;
            if(!empty($line['lot_no_line_id'])){
                $lot=PurchaseLine::whereKey($line['lot_no_line_id'])->where('variation_id',$variation->id)->whereHas('transaction',fn($q)=>$q->where('business_id',$actor->business_id)->where('location_id',$form['location_id']))->lockForUpdate()->firstOrFail();
                $lots[$lot->id]=($lots[$lot->id]??0)+$quantity;
                abort_if($lots[$lot->id]>$lot->quantity-$lot->quantity_sold-$lot->quantity_adjusted-$lot->quantity_returned-($lot->mfg_quantity_used??0)+0.000001,409,'The selected lot no longer has enough stock.');
            }
            $line=Arr::only($line,['product_id','variation_id','quantity','unit_price','lot_no_line_id']);$total+=$quantity*$price;
        }unset($line);
        ksort($needs);foreach($needs as $variation=>$quantity)abort_if($quantity>(float)VariationLocationDetails::where('variation_id',$variation)->where('location_id',$form['location_id'])->lockForUpdate()->value('qty_available')+0.000001,409,'Current location stock is insufficient. The adjustment remains saved on this device.');
        abort_unless(is_scalar($form['total_amount_recovered']??0),422,'Enter a valid recovered amount.');$recovered=$util->num_uf($form['total_amount_recovered']??0);
        abort_unless(is_finite((float)$recovered)&&$recovered>=0&&$recovered<=999999999,422,'Enter a valid recovered amount.');
        $form['total_amount_recovered']=$form['total_amount_recovered']??'0';$form['final_total']=$total;
        if(!empty($form['ref_no']))abort_if(Transaction::where('business_id',$actor->business_id)->where('type','stock_adjustment')->where('ref_no',$form['ref_no'])->exists(),422,'This adjustment reference is already in use.');
        return Arr::only($form,['location_id','transaction_date','adjustment_type','ref_no','additional_notes','total_amount_recovered','final_total','products']);
    }
    public function synchronize($actor,array $input): array
    {
        $action=$input['type']==='adjustment.create'?'create':'delete';abort_unless(self::permissions($actor)[$action],403);
        return DB::transaction(function()use($actor,$input,$action){
            Business::whereKey($actor->business_id)->lockForUpdate()->firstOrFail();$fingerprint=hash('sha256',json_encode(Arr::sortRecursive($input),JSON_THROW_ON_ERROR));
            $old=OfflineOperation::where('business_id',$actor->business_id)->where('user_id',$actor->id)->where('operation_id',$input['operationId'])->first();
            if($old){abort_unless(hash_equals($old->fingerprint,$fingerprint),409,'This operation already belongs to different data.');return $old->result;}
            abort_unless(app(ModuleUtil::class)->isSubscribed($actor->business_id),403);$existing=null;$form=[];
            if($action==='create')$form=$this->validateForm($actor,$input['form']);
            else{$existing=self::scope($actor)->lockForUpdate()->findOrFail($input['targetId']);$record=self::record($existing);abort_unless(hash_equals($record['version'],$input['version']),409,'This stock adjustment changed on the server. Review it before deleting.');}
            $original=request();$nested=Request::create($original->root().'/stock-adjustments'.($existing?'/'.$existing->id:''),$existing?'DELETE':'POST',$form,$original->cookies->all(),[],$original->server->all());
            $nested->setLaravelSession($original->session());$nested->setUserResolver(fn()=>$actor);$nested->headers->set('Content-Type','application/x-www-form-urlencoded');$nested->headers->set('X-Requested-With','XMLHttpRequest');$nested->attributes->set('offline_adjustment_sync',true);
            $before=$record??null;$response=OfflinePos::invoke($nested,fn()=>$existing?app(StockAdjustmentController::class)->destroy($existing->id):app(StockAdjustmentController::class)->store($nested));
            if($existing){abort_unless(!empty($response['success'])&&!Transaction::whereKey($existing->id)->exists(),422,$response['msg']??'The adjustment was not deleted.');$record=['id'=>$existing->id,'deleted'=>true];}
            else{$id=$nested->attributes->get('offline_adjustment_id');abort_unless($id,422,'The adjustment was not accepted. Your saved form remains on this device.');$record=self::record(self::scope($actor)->findOrFail($id));}
            $scope=$before??$record;$stock=VariationLocationDetails::where('location_id',$scope['location_id'])->whereIn('variation_id',array_column($scope['lines'],'variation_id'))->get(['variation_id','location_id','qty_available'])->toArray();
            $result=['accepted'=>true,'operationId'=>$input['operationId'],'record'=>$record,'stock'=>$stock,'confirmedAt'=>(int)round(microtime(true)*1000)];
            OfflineOperation::create(['business_id'=>$actor->business_id,'user_id'=>$actor->id,'operation_id'=>$input['operationId'],'fingerprint'=>$fingerprint,'result'=>$result]);return $result;
        },3);
    }
}
