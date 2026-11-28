@can('brand.update')
<button data-href="{{ action([\App\Http\Controllers\BrandController::class, 'edit'], [$id]) }}" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary edit_brand_button"><i class="glyphicon glyphicon-edit"></i> @lang('messages.edit')</button>
&nbsp;
@endcan
@can('brand.delete')
<button data-href="{{ action([\App\Http\Controllers\BrandController::class, 'destroy'], [$id]) }}" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error delete_brand_button"><i class="glyphicon glyphicon-trash"></i> @lang('messages.delete')</button>
@endcan
