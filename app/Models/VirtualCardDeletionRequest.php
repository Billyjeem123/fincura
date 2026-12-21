<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class VirtualCardDeletionRequest extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'virtual_card_id',
        'reason',
        'status',
        'requested_at',
        'reviewed_at',
        'reviewed_by',
        'admin_note',
        'delete_token'
    ];

    public  function user()
    {
        return $this->belongsTo(User::class,'user_id')->select('id','first_name','last_name', 'email');
    }


    public function virtual_cards()
    {
        return $this->hasMany(UserVirtualCard::class, 'id', 'virtual_card_id')->select('card_id','id','name', 'brand', 'type', 'api_response');
    }
}
