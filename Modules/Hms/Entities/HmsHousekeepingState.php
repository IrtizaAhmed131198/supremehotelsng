<?php

namespace Modules\Hms\Entities;

use Illuminate\Database\Eloquent\Model;

class HmsHousekeepingState extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['dnd' => 'boolean', 'version' => 'integer'];
}
