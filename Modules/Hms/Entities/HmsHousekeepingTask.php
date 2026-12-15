<?php

namespace Modules\Hms\Entities;

use Illuminate\Database\Eloquent\Model;

class HmsHousekeepingTask extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['due_at' => 'datetime', 'accepted_at' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime', 'version' => 'integer'];

    public function room() { return $this->belongsTo(HmsRoom::class, 'hms_room_id')->withTrashed(); }
    public function assignee() { return $this->belongsTo(\App\User::class, 'assignee_id')->withTrashed(); }
    public function getReferenceAttribute() { return 'HK-'.str_pad($this->id, 6, '0', STR_PAD_LEFT); }
}
