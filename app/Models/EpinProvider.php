<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EpinProvider extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'image',
        'airtime_code',
    ];
}
