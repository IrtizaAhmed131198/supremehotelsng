<?php
namespace Modules\Hms\Entities;
use Illuminate\Database\Eloquent\Model;
class HmsPoolFacility extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['weekdays'=>'array', 'visitor_types'=>'array', 'active'=>'boolean', 'allow_walkins'=>'boolean','notifications_enabled'=>'boolean', 'version'=>'integer'];
}
