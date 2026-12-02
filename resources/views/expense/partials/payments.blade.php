<div class="modal-dialog modal-lg" role="document"><div class="modal-content">
    <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Close">&times;</button><h4 class="modal-title">@lang('purchase.view_payments') #<span data-offline-expense="ref_no">{{ $record['ref_no'] ?? '' }}</span></h4></div>
    <div class="modal-body">
        <p>@lang('sale.total_amount'): <span class="display_currency" data-currency_symbol="true" data-offline-expense="final_total">{{ $record['final_total'] ?? '' }}</span></p>
        <p>@lang('sale.total_paid'): <span class="display_currency" data-currency_symbol="true" data-offline-expense="amount_paid">{{ $record['amount_paid'] ?? '' }}</span></p>
        <p>@lang('purchase.payment_due'): <span class="display_currency" data-currency_symbol="true" data-offline-expense="payment_due">{{ $record['payment_due'] ?? '' }}</span></p>
        <div class="table-responsive"><table class="table table-bordered"><thead><tr><th>@lang('purchase.payment_method')</th><th>@lang('sale.amount')</th><th>@lang('lang_v1.paid_on')</th></tr></thead><tbody data-offline-expense-payments></tbody></table></div>
    </div>
    <div class="modal-footer"><button type="button" class="tw-dw-btn tw-dw-btn-neutral" data-dismiss="modal">@lang('messages.close')</button></div>
</div></div>
