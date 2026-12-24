<?php

namespace App\Console\Commands;

class HmsReadiness extends \Illuminate\Console\Command
{
    protected $signature = 'hms:readiness {business : Existing business ID} {--json : Emit a JSON inventory}';
    protected $description = 'Read-only HMS configuration inventory; never creates setup, grants roles or certifies operational acceptance';

    public function handle(): int
    {
        if (!ctype_digit((string)$this->argument('business')) || (int)$this->argument('business')<1) {
            $this->error('Supply an existing positive business ID.'); return 1;
        }
        $report=app(\Modules\Hms\Services\HmsReadiness::class)->inspect((int)$this->argument('business'));
        if ($this->option('json')) $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        else {
            $this->table(['Check','Status','Detail'],array_map(fn($row)=>[$row['key'],$row['status'],json_encode($row['detail'])],$report['checks']));
            $this->warn('Manual staff/device/scheduler acceptance and separately authorised rollout remain required.');
        }
        return $report['configuration_gaps'] ? 2 : 0;
    }
}
