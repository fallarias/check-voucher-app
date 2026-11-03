<?php

namespace App\Models;

use App\Support\DeviceInfo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class SecurityLogs extends Model
{
        protected $fillable = [
        'user_id', 'action', 'route_name', 'method', 'url', 'details', 'changes',
        'ip_address', 'mac_address', 'device_type', 'user_agent', 'created_at',
    ];

    protected $casts = ['changes' => 'array'];

    // The old insert never set a date, so the database fills it in.
    // If your table has created_at / updated_at columns, remove this line.
    public $timestamps = false;
}
