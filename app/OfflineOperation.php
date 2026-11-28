<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

class OfflineOperation extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['result' => 'array'];
}
