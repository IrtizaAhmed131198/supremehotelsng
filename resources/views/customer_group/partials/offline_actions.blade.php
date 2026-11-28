@can('customer.update')
<button data-href="{{ action([\App\Http\Controllers\CustomerGroupController::class, 'edit'], [$id]) }}" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary tw-m-0.5 edit_customer_group_button"><i class="glyphicon glyphicon-edit"></i> @lang('messages.edit')</button>&nbsp;
@endcan
@can('customer.delete')
<button data-href="{{ action([\App\Http\Controllers\CustomerGroupController::class, 'destroy'], [$id]) }}" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error tw-m-0.5 delete_customer_group_button"><i class="glyphicon glyphicon-trash"></i> @lang('messages.delete')</button>
@endcan
