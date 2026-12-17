<?php

namespace Modules\Hms\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class HmsRoomUnavailable extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function room() { return $this->belongsTo(HmsRoom::class, 'hms_rooms_id'); }
}
