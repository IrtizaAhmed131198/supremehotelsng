<button data-href="{{ action([\App\Http\Controllers\SellingPriceGroupController::class, 'edit'], [$id]) }}" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary btn-modal" data-container=".view_modal"><i class="glyphicon glyphicon-edit"></i> @lang('messages.edit')</button>
&nbsp;
<button data-href="{{ action([\App\Http\Controllers\SellingPriceGroupController::class, 'destroy'], [$id]) }}" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error delete_spg_button"><i class="glyphicon glyphicon-trash"></i> @lang('messages.delete')</button>
&nbsp;
<button data-href="{{ action([\App\Http\Controllers\SellingPriceGroupController::class, 'activateDeactivate'], [$id]) }}" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs @if($is_active) tw-dw-btn-error @else tw-dw-btn-success @endif activate_deactivate_spg"><i class="fas fa-power-off"></i> @if($is_active) @lang('messages.deactivate') @else @lang('messages.activate') @endif</button>
