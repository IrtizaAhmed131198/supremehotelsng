<?php
namespace Modules\Hms\Entities;
use Illuminate\Database\Eloquent\Model;

class HmsPhotographyPermit extends Model
{
    protected $guarded=['id'];
    protected $casts=['snapshot'=>'array','version'=>'integer'];
}
