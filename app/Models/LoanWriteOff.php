<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One write-off of a loan (see LoanWriteOffService). The client still owes
 * what was written off; payments taken afterwards carry its id
 * (loan_payments.write_off_id) and count as recoveries.
 */
class LoanWriteOff extends Model
{
    protected $table = 'loan_write_offs';

    protected $guarded = ['id'];

    protected $casts = [
        'written_off_on' => 'date',
        'reversed_at'    => 'datetime',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id')->withDefault();
    }

    public function created_by()
    {
        return $this->belongsTo(User::class, 'created_user_id')->withDefault();
    }

    public function reversed_by_user()
    {
        return $this->belongsTo(User::class, 'reversed_by')->withDefault();
    }

    public function recoveries()
    {
        return $this->hasMany(LoanPayment::class, 'write_off_id');
    }

    public function isReversed(): bool
    {
        return $this->reversed_at !== null;
    }

    /**
     * Paid on the loan since it was written off. total_amount is what went
     * to the loan; any extra the client paid is kept apart (overpayment).
     */
    public function getRecoveredAttribute(): float
    {
        return round((float) LoanPayment::withoutGlobalScopes()->where('write_off_id', $this->id)->sum('total_amount'), 2);
    }

    /** Still to recover: what was written off less what has come in since. */
    public function getOutstandingAttribute(): float
    {
        return max(0, round((float) $this->amount - $this->recovered, 2));
    }

    public function scopeActive($query)
    {
        return $query->whereNull('reversed_at');
    }
}
