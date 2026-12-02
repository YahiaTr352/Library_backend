<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PendingRegistration extends Model
{
    protected $primaryKey = 'phone';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = [
        'phone',
        'name',
        'father_name',
        'surname',
        'residence',
        'birth_date',
        'password',
        'otp_hash',
        'attempts',
        'expires_at',
        'resend_after',
    ];

    protected $hidden = ['password', 'otp_hash'];
}
