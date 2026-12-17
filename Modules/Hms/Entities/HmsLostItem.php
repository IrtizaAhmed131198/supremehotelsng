<?php
namespace Modules\Hms\Entities;
use Illuminate\Database\Eloquent\Model;
class HmsLostItem extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['version' => 'integer', 'found_at' => 'datetime', 'released_at' => 'datetime'];
    public function room() { return $this->belongsTo(HmsRoom::class, 'room_id')->withTrashed(); }
    public function finder() { return $this->belongsTo(\App\User::class, 'finder_id')->withTrashed(); }
    public function getReferenceAttribute() { return 'LF-'.str_pad($this->id, 6, '0', STR_PAD_LEFT); }
}
