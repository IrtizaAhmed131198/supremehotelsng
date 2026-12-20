<?php
namespace Modules\Hms\Notifications;
class PoolNotification extends \Illuminate\Notifications\Notification
{
    public function via($notifiable) {return ['database'];}
}
