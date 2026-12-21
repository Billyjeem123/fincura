<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BroadcastMessage extends Model
{
    use HasFactory;

    protected $table = 'broadcasted_messages';

    protected $fillable = [
        'user_id', 'title', 'message', 'priority', 'sent_at', 'image'
    ];

}
