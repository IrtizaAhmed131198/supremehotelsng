@can('unit.update')
<button data-href="{{ action([\App\Http\Controllers\UnitController::class, 'edit'], [$id]) }}" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary edit_unit_button"><i class="glyphicon glyphicon-edit"></i> @lang('messages.edit')</button>
&nbsp;
@endcan
@can('unit.delete')
<button data-href="{{ action([\App\Http\Controllers\UnitController::class, 'destroy'], [$id]) }}" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error delete_unit_button"><i class="glyphicon glyphicon-trash"></i> @lang('messages.delete')</button>
@endcan
