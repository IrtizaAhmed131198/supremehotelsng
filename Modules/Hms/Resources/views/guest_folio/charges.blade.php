<div class="table-responsive">
    <table class="table table-bordered table-striped">
        <thead><tr><th>Date / Invoice</th><th>Department / Room</th><th>Order details</th><th>Charges</th><th>Paid</th><th>Outstanding</th></tr></thead>
        <tbody>
        @foreach($folio['rows'] as $row)
            @php $charge = $row['transaction']; @endphp
            <tr>
                <td>{{ $charge->transaction_date }}<br>{{ $charge->invoice_no ?: $charge->ref_no }}</td>
                <td>{{ $charge->type === 'hms_booking' ? 'Accommodation & booking extras' : ($charge->location->name ?? 'POS') }}
                    @if($charge->hms_room_number)<br>Room {{ $charge->hms_room_number }}@endif
                </td>
                <td>
                    @foreach($charge->sell_lines as $line)
                        <div>{{ $line->product->name ?? 'Item' }} × {{ (float) $line->quantity }}
                            @if($line->quantity_returned > 0) (returned: {{ (float) $line->quantity_returned }}) @endif
                        </div>
                    @endforeach
                    @if($charge->type === 'hms_booking') Room charges and services recorded on this booking @endif
                </td>
                <td>@format_currency($row['total'])</td>
                <td>@format_currency($row['paid'])</td>
                <td>@format_currency($row['due'])
                    @if($row['due'] <= 0 && $row['credit'] <= 0)<br><span class="label label-success">Paid</span>
                    @elseif($row['due'] > 0)<br><small>{{ $row['paid'] > 0 ? 'Partly paid' : 'Unpaid' }}</small>@endif
                    @if($row['credit'] > 0)<br><span class="text-danger">Refund / credit: @format_currency($row['credit'])</span>@endif
                </td>
            </tr>
        @endforeach
        </tbody>
        <tfoot><tr><th colspan="3">Guest account total</th><th>@format_currency($folio['total'])</th><th>@format_currency($folio['paid'])</th><th>@format_currency($folio['due'])</th></tr></tfoot>
    </table>
</div>
@if($folio['pending_orders'])
    <div class="alert alert-warning">This stay has draft or suspended POS orders. Finalize or delete them before checkout.</div>
@endif
@if($folio['credit'] > 0)
    <div class="alert alert-warning">Resolve the outstanding refund / overpayment before settling or checking out this guest.</div>
@endif
<p class="text-muted">Only server-confirmed orders appear here. Synchronize pending offline orders before checkout.</p>
