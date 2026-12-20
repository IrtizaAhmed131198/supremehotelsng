<?php
namespace Modules\Hms\Entities;
use Illuminate\Database\Eloquent\Model;
class HmsPoolBooking extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['snapshot'=>'array', 'version'=>'integer','walkin'=>'boolean'];
    public function getReferenceAttribute() { return 'POOL-'.$this->id; }
}
