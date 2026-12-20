<?php
namespace Modules\Hms\Entities;
use Illuminate\Database\Eloquent\Model;
class HmsPoolRate extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['active'=>'boolean', 'complimentary'=>'boolean', 'version'=>'integer'];
}
