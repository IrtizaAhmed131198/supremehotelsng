<?php
namespace Modules\Hms\Exports;
use Maatwebsite\Excel\Concerns\{FromArray,WithHeadings,WithCustomValueBinder};
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
class HousekeepingReportExport extends StringValueBinder implements FromArray,WithHeadings,WithCustomValueBinder
{
    public function __construct(private array $report) {}
    public function array(): array {return $this->report['rows'];}
    public function headings(): array {return $this->report['headers'];}
}
