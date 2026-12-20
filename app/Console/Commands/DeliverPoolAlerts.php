<?php
namespace App\Console\Commands;
class DeliverPoolAlerts extends \Illuminate\Console\Command
{
    protected $signature='hms:deliver-pool-alerts';
    protected $description='Capture overdue Pool exits and retry authorised in-app Pool alerts';
    public function handle(){ $alerts=app(\Modules\Hms\Services\PoolAlerts::class);$alerts->capture();$this->info((string)$alerts->deliver());return 0; }
}
