<button data-href="{{ action([\App\Http\Controllers\VariationTemplateController::class, 'edit'], [$id]) }}" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary edit_variation_button"><i class="glyphicon glyphicon-edit"></i> @lang('messages.edit')</button>
&nbsp;
@if(empty($total_pv))
<button data-href="{{ action([\App\Http\Controllers\VariationTemplateController::class, 'destroy'], [$id]) }}" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error delete_variation_button"><i class="glyphicon glyphicon-trash"></i> @lang('messages.delete')</button>
@endif
