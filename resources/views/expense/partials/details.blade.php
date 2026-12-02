<div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
        <div class="modal-header">
            <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            <h4 class="modal-title">@lang('lang_v1.expense') #<span data-offline-expense="ref_no">{{ $record['ref_no'] ?? '' }}</span></h4>
        </div>
        <div class="modal-body">
            <dl class="dl-horizontal">
                @foreach(['transaction_date'=>'messages.date','location_name'=>'business.location','category'=>'expense.expense_category','sub_category'=>'product.sub_category','expense_for_name'=>'expense.expense_for','contact_name'=>'lang_v1.expense_for_contact','type_label'=>'lang_v1.type','payment_status'=>'purchase.payment_status','tax'=>'product.applicable_tax','final_total'=>'sale.total_amount','amount_paid'=>'sale.total_paid','payment_due'=>'purchase.payment_due','additional_notes'=>'expense.expense_note'] as $field=>$label)
                    <dt>{{ __($label) }}</dt><dd><span data-offline-expense="{{ $field }}" @if(in_array($field,['final_total','amount_paid','payment_due'])) class="display_currency" data-currency_symbol="true" @endif>{{ $record[$field] ?? '' }}</span></dd>
                @endforeach
            </dl>
            <div class="table-responsive"><table class="table table-bordered"><thead><tr><th>@lang('purchase.payment_method')</th><th>@lang('sale.amount')</th><th>@lang('messages.date')</th></tr></thead><tbody data-offline-expense-payments>
                @foreach($record['payments'] ?? [] as $payment)<tr><td>{{ $payment['method'] }}</td><td><span class="display_currency" data-currency_symbol="true">{{ $payment['amount'] }}</span></td><td>{{ $payment['paid_on'] ?? '' }}</td></tr>@endforeach
            </tbody></table></div>
        </div>
        <div class="modal-footer"><button type="button" class="tw-dw-btn tw-dw-btn-neutral" data-dismiss="modal">@lang('messages.close')</button></div>
    </div>
</div>
