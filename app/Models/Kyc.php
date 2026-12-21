<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Kyc extends Model
{
    use HasFactory;


    protected $table = 'kyc';

    protected $guarded = [];

    protected $casts =[
        'webhook' => 'array',
        'bv_is_available' => 'boolean',
    ];


    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
