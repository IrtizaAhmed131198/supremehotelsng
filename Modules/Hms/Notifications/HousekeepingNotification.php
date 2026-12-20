<?php
namespace Modules\Hms\Notifications;
use Illuminate\Notifications\Notification;
class HousekeepingNotification extends Notification
{
    public function via($notifiable) { return ['database']; }
}
