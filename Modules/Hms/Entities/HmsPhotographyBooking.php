<?php
namespace Modules\Hms\Entities;

use Illuminate\Database\Eloquent\Model;

class HmsPhotographyBooking extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['snapshot'=>'array','operational_snapshot'=>'array', 'equipment'=>'array', 'version'=>'integer'];
    public function getReferenceAttribute() { return 'PHOTO-'.$this->id; }
}
