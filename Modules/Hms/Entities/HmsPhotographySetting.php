<?php
namespace Modules\Hms\Entities;

use Illuminate\Database\Eloquent\Model;

class HmsPhotographySetting extends Model
{
    protected $table = 'hms_photography_settings';
    protected $guarded = ['id'];
    protected $casts = ['config'=>'array', 'active'=>'boolean', 'version'=>'integer', 'sort_order'=>'integer'];
}
