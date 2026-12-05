<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DocumentFolioCounter extends Model
{
    protected $fillable = ['user_id', 'series', 'next_value'];
}
