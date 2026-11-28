@can('category.update')
<button data-href="{{ action([\App\Http\Controllers\TaxonomyController::class, 'edit'], [$id]) }}?type=product" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary edit_category_button"><i class="glyphicon glyphicon-edit"></i>@lang('messages.edit')</button>
@endcan
@can('category.delete')
&nbsp;<button data-href="{{ action([\App\Http\Controllers\TaxonomyController::class, 'destroy'], [$id]) }}" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error delete_category_button"><i class="glyphicon glyphicon-trash"></i> @lang('messages.delete')</button>
@endcan
