<?php
namespace Modules\Hms\Services;

/** Narrow, exception-safe write scope for canonical native Pool financial records. */
class PoolPosting
{
    private int $depth=0;
    public function run(callable $work) { $this->depth++;try{return $work();}finally{$this->depth--;} }
    public function guard($model): void
    {
        if($this->depth)return;
        $transaction=$model instanceof \App\Transaction ? $model : \App\Transaction::find($model->getOriginal('transaction_id') ?: $model->transaction_id);
        $isPool=$transaction && ($transaction->source==='hms_pool' || $transaction->getOriginal('source')==='hms_pool');
        if(!$isPool && $transaction?->return_parent_id)$isPool=\App\Transaction::whereKey($transaction->return_parent_id)->where('source','hms_pool')->exists();
        if(!$isPool && !($model instanceof \App\Transaction) && $model->isDirty('transaction_id'))$isPool=\App\Transaction::whereKey($model->transaction_id)->where('source','hms_pool')->exists();
        abort_if($isPool,422,'Use Pool reception/billing for this service charge. Guest-account collection also supports authorised Pool payments.');
    }
}
