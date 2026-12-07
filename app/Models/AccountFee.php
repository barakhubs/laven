<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A member's one-time account creation fee (see AccountFeeService). */
class AccountFee extends Model
{
    const CASH     = 'cash';
    const DEDUCTED = 'deducted';

    protected $fillable = ['member_id', 'amount', 'paid_on', 'method', 'loan_id', 'note', 'created_user_id'];

    protected $casts = ['paid_on' => 'date', 'amount' => 'float'];

    public function member()
    {
        return $this->belongsTo(Member::class)->withoutGlobalScopes();
    }

    public function loan()
    {
        return $this->belongsTo(Loan::class)->withoutGlobalScopes();
    }

    public function created_by()
    {
        return $this->belongsTo(User::class, 'created_user_id')->withDefault();
    }

    public function getMethodLabelAttribute(): string
    {
        return $this->method === self::DEDUCTED ? _lang('Deducted from loan payout') : _lang('Cash');
    }
}
