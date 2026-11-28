<div class="btn-group"><button type="button" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-info tw-w-max dropdown-toggle" data-toggle="dropdown" aria-expanded="false">@lang('messages.actions')<span class="caret"></span><span class="sr-only">Toggle Dropdown</span></button>
<ul class="dropdown-menu dropdown-menu-left" role="menu">
<li><a href="{{ action([\App\Http\Controllers\ContactController::class, 'edit'], [$id]) }}" class="edit_contact_button"><i class="glyphicon glyphicon-edit"></i>@lang('messages.edit')</a></li>
<li><a href="{{ action([\App\Http\Controllers\ContactController::class, 'destroy'], [$id]) }}" class="delete_contact_button"><i class="glyphicon glyphicon-trash"></i>@lang('messages.delete')</a></li>
</ul></div>
