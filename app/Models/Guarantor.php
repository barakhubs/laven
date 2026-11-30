<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Guarantor extends Model {

    /** A member whose savings back the loan (the guaranteed amount is blocked). */
    const MEMBER = 'member';

    /** Someone outside the system, recorded by name, phone, NIN and address. Nothing is blocked. */
    const EXTERNAL = 'external';

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'guarantors';

    public function member() {
        return $this->belongsTo('App\Models\Member', 'member_id')->withDefault();
    }

    public function loan() {
        return $this->belongsTo('App\Models\Loan', 'loan_id')->withDefault();
    }

    public function savingsAccount() {
        return $this->belongsTo('App\Models\SavingsAccount', 'savings_account_id')->withDefault();
    }

    public function isExternal(): bool {
        return $this->guarantor_type === self::EXTERNAL;
    }

    /** The guarantor's name, whether a member or an outside person. */
    public function getDisplayNameAttribute(): string {
        return $this->isExternal() ? (string) $this->name : (string) $this->member->name;
    }

    /** Phone to reach the guarantor on. */
    public function getDisplayPhoneAttribute(): ?string {
        return $this->isExternal() ? $this->phone : $this->member->mobile;
    }

    public function getDisplayNinAttribute(): ?string {
        return $this->isExternal() ? $this->nin : $this->member->nin;
    }

    public function getCreatedAtAttribute($value) {
        $date_format = get_date_format();
        $time_format = get_time_format();
        return \Carbon\Carbon::parse($value)->format("$date_format $time_format");
    }

    public function getUpdatedAtAttribute($value) {
        $date_format = get_date_format();
        $time_format = get_time_format();
        return \Carbon\Carbon::parse($value)->format("$date_format $time_format");
    }
}
