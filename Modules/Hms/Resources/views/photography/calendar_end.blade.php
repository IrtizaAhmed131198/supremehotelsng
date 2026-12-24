@if($slot->overdue ?? false)Still present — actual exit required @else{{ \Carbon\CarbonImmutable::parse($slot->buffered_end,'UTC')->tz($zone)->format('d M H:i') }}@endif
