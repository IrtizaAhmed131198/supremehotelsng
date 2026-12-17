<?php

namespace Modules\Hms\Entities;

use Illuminate\Database\Eloquent\Model;

class HmsServiceTicket extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['version' => 'integer', 'received_at' => 'datetime', 'due_at' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime', 'resolved_at' => 'datetime', 'closed_at' => 'datetime', 'block_released_at' => 'datetime'];

    public function room() { return $this->belongsTo(HmsRoom::class, 'hms_room_id')->withTrashed(); }
    public function assignee() { return $this->belongsTo(\App\User::class, 'assignee_id')->withTrashed(); }
    public function getReferenceAttribute() { return ($this->kind === 'request' ? 'REQ-' : 'FAULT-').str_pad($this->id, 6, '0', STR_PAD_LEFT); }
}
