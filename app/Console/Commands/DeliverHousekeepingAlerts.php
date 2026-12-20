<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
class DeliverHousekeepingAlerts extends Command
{
    protected $signature='hms:deliver-housekeeping-alerts';
    protected $description='Retry pending in-app housekeeping notifications without sending external messages';
    public function handle() { $alerts=app(\Modules\Hms\Services\HousekeepingAlerts::class);$alerts->captureOverdue();$this->info((string)$alerts->deliver()); return 0; }
}
