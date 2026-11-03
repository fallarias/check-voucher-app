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
        'title_id',
        'amount',
        'new_amount',
        'payee_name',
        'payee_email',
        'status',
        'check_number',
        'dv_number',
        'date_check',
    ];

    public function office()
    {
        return $this->belongsTo(Offices::class, 'office_id'); // Adjust 'user_id' if your column name differs
    }

    public function document()
    {
        return $this->belongsTo(Documents::class, 'document_id'); // Adjust 'user_id' if your column name differs
    }

    public function title()
    {
        return $this->belongsTo(Titles::class, 'title_id'); // Adjust 'user_id' if your column name differs
    }
}
