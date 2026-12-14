<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserDevice extends Model
{
    protected $table = 'v2_user_device';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = ['hwid_hash', 'uuid'];
    protected $casts = [
        'user_id' => 'integer',
        'slot' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
    ];

    public function scopeBoundTo($query, int $userId)
    {
        return $query->where('user_id', $userId)->whereNotNull('slot');
    }
}
