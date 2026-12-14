<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Vouchers extends Model
{
    protected $fillable = [
        'id_number',
        'submitted_by',
        'particulars',
        'email',
        'document_id',
        'office_id',
        'fund_id',
        'amount',
        'new_amount',
        'payee_name',
        'payee_email',
        'status',
        'check_number',
        'dv_number',
        'is_cancelled',
        'date_check',
        'date_voucher'
    ];

    protected $casts = [
        'is_cancelled' => 'boolean',
    ];

    public function office()
    {
        return $this->belongsTo(Offices::class, 'office_id'); // Adjust 'user_id' if your column name differs
    }

    public function document()
    {
        return $this->belongsTo(Documents::class, 'document_id'); // Adjust 'user_id' if your column name differs
    }

    public function fund()
    {
        return $this->belongsTo(Fund::class, 'fund_id'); // Adjust 'user_id' if your column name differs
    }
}
