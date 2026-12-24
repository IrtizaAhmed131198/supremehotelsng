<?php
namespace Modules\Hms\Services;

/** Only the Photography workflow may change its native financial records. */
class PhotographyPosting
{
    private int $depth=0;
    public function run(callable $work){$this->depth++;try{return $work();}finally{$this->depth--;}}
    public function guard($model): void
    {
        if($this->depth)return;
        $transactions=$model instanceof \App\Transaction ? [$model] : \App\Transaction::whereIn('id',array_filter([$model->transaction_id,$model->getOriginal('transaction_id')]))->get();
        foreach($transactions as $t){
            $photo=$t->source==='hms_photography' || $t->getOriginal('source')==='hms_photography';
            if(!$photo && $t->return_parent_id)$photo=\App\Transaction::whereKey($t->return_parent_id)->where('source','hms_photography')->exists();
            abort_if($photo,422,'Use Photography billing for these service charges and payments.');
        }
    }
}
