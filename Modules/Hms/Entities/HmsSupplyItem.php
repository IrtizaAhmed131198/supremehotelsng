<?php
namespace Modules\Hms\Entities;
use Illuminate\Database\Eloquent\Model;
class HmsSupplyItem extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['version' => 'integer'];
    public function variation() { return $this->belongsTo(\App\Variation::class)->withTrashed(); }
    public function location() { return $this->belongsTo(\App\BusinessLocation::class); }
    public function balances() { return $this->hasMany(HmsSupplyBalance::class, 'item_id'); }
}
