<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Loan extends Model {

    /** loans.status: 0 pending, 1 active, 2 completed, 3 cancelled, 4 written off. */
    const WRITTEN_OFF = 4;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'loans';

    protected static function booted() {
        static::addGlobalScope('borrower_id', function (Builder $builder) {
            if (auth()->check() && auth()->user()->user_type == 'user') {
                // Same rule as the Branch/Member traits: all-branch staff are only narrowed
                // when they have picked a branch in the switcher.
                if (auth()->user()->all_branch_access == 1) {
                    if (session('branch_id') != '') {
                        $branch_id = session('branch_id') == 'default' ? null : session('branch_id');
                        return $builder->whereHas('borrower', function (Builder $query) use ($branch_id) {
                            $query->where('branch_id', $branch_id);
                        });
                    }
                } else {
                    return $builder->whereHas('borrower', function (Builder $query) {
                        $query->where('branch_id', auth()->user()->branch_id);
                    });
                }
            } else {
                if (session('branch_id') != '') {
                    $branch_id = session('branch_id') == 'default' ? null : session('branch_id');
                    return $builder->whereHas('borrower', function (Builder $query) use ($branch_id) {
                        $query->where('branch_id', $branch_id);
                    });
                }
            }
        });

        // Domain scoping: only active when SetLoanDomainScope middleware has
        // run (i.e. we're inside a real HTTP web request). Console commands,
        // queued jobs, and cron never have this binding, so they always see
        // every loan regardless of product — this is intentional, see the
        // middleware's docblock.
        static::addGlobalScope('domain_scope', function (Builder $builder) {
            if (! app()->bound('loan_domain_scope')) {
                return;
            }

            $restrictedIds = static::restrictedLoanProductIds();

            if ($restrictedIds->isEmpty()) {
                return;
            }

            if (app('loan_domain_scope') === 'emergency') {
                $builder->whereIn('loan_product_id', $restrictedIds);
            } else {
                $builder->whereNotIn('loan_product_id', $restrictedIds);
            }
        });
    }

    /**
     * IDs of loan products flagged is_domain_restricted = true (e.g. Emergency
     * Loan). Cached for the duration of the request since this is looked up
     * on every Loan query.
     */
    public static function restrictedLoanProductIds() {
        return once(function () {
            return \App\Models\LoanProduct::where('is_domain_restricted', true)->pluck('id');
        });
    }

    /**
     * Explicit, chainable version of the domain scope for use in queries on
     * related models (LoanRepayment, LoanPayment, LoanCreditScore, etc.)
     * that don't automatically inherit Loan's global scope.
     */
    public function scopeForCurrentLoanDomain(Builder $query) {
        if (! app()->bound('loan_domain_scope')) {
            return $query;
        }

        $restrictedIds = static::restrictedLoanProductIds();

        if ($restrictedIds->isEmpty()) {
            return $query;
        }

        if (app('loan_domain_scope') === 'emergency') {
            return $query->whereIn('loan_product_id', $restrictedIds);
        }

        return $query->whereNotIn('loan_product_id', $restrictedIds);
    }

    public function borrower() {
        return $this->belongsTo('App\Models\Member', 'borrower_id')->withDefault();
    }

    public function currency() {
        return $this->belongsTo('App\Models\Currency', 'currency_id')->withDefault();
    }

    public function loan_product() {
        return $this->belongsTo('App\Models\LoanProduct', 'loan_product_id')->withDefault();
    }

    public function disburseTransaction() {
        return $this->hasOne('App\Models\Transaction', 'loan_id')
            ->where('type', 'Loan');
    }

    public function approved_by() {
        return $this->belongsTo('App\Models\User', 'approved_user_id')->withDefault();
    }

    public function created_by() {
        return $this->belongsTo('App\Models\User', 'created_user_id')->withDefault();
    }

    public function collaterals() {
        return $this->hasMany('App\Models\LoanCollateral', 'loan_id');
    }

    public function guarantors() {
        return $this->hasMany('App\Models\Guarantor', 'loan_id');
    }

    public function repayments() {
        return $this->hasMany('App\Models\LoanRepayment', 'loan_id');
    }

    /**
     * Run $callback with the loan domain scope set to $loans: 'main',
     * 'emergency', or 'all' (lifts it, so this model's domain_scope and
     * forCurrentLoanDomain() see every loan). The request's own scope is
     * put back afterwards.
     */
    public static function withLoanDomain(string $loans, callable $callback)
    {
        $wasBound = app()->bound('loan_domain_scope');
        $previous = $wasBound ? app('loan_domain_scope') : null;

        if ($loans === 'all') {
            app()->offsetUnset('loan_domain_scope');
        } else {
            app()->instance('loan_domain_scope', $loans);
        }

        try {
            return $callback();
        } finally {
            if ($wasBound) {
                app()->instance('loan_domain_scope', $previous);
            } else {
                app()->offsetUnset('loan_domain_scope');
            }
        }
    }

    /**
     * Portfolio at risk: the outstanding principal of active loans with an
     * installment past its due date and unpaid, as a % of the outstanding
     * principal of all active loans.
     */
    public static function portfolioAtRisk($currencyId): float
    {
        $outstanding = 'COALESCE(SUM(applied_amount - COALESCE(total_paid, 0)), 0)';
        $active      = static::where('currency_id', $currencyId)->where('status', 1);

        $total  = (float) (clone $active)->selectRaw("$outstanding as total")->value('total');
        // Overdue, or rescheduled and not yet paying on time under the new
        // plan (a reschedule makes a loan look current straight away).
        $rescheduled = LoanReschedule::atRiskLoanIds();
        $atRisk = (float) (clone $active)
            ->where(fn ($q) => $q
                ->whereHas('repayments', fn ($q) => $q->where('status', 0)->where('repayment_date', '<', date('Y-m-d')))
                ->orWhereIn('loans.id', $rescheduled ?: [0]))
            ->selectRaw("$outstanding as total")
            ->value('total');

        return $total > 0 ? round(($atRisk / $total) * 100, 1) : 0;
    }

    public function reschedules() {
        return $this->hasMany(LoanReschedule::class, 'loan_id');
    }

    public function writeOffs() {
        return $this->hasMany(LoanWriteOff::class, 'loan_id');
    }

    /** The write-off in force (not reversed), if any. A fully recovered loan keeps it. */
    public function activeWriteOff() {
        return $this->hasOne(LoanWriteOff::class, 'loan_id')->whereNull('reversed_at')->latestOfMany();
    }

    /** Status label and badge colour, e.g. ['Written Off', 'dark']. */
    public static function statusLabel($status): array {
        return match ((int) $status) {
            0                  => [_lang('Pending'), 'warning'],
            1                  => [_lang('Approved'), 'success'],
            2                  => [_lang('Completed'), 'info'],
            3                  => [_lang('Cancelled'), 'danger'],
            self::WRITTEN_OFF  => [_lang('Written Off'), 'dark'],
            default            => [_lang('Unknown'), 'secondary'],
        };
    }

    public function payments() {
        return $this->hasMany('App\Models\LoanPayment', 'loan_id');
    }

    public function credit_score() {
        return $this->hasOne('App\Models\LoanCreditScore', 'loan_id')->withDefault(['score' => 100]);
    }

    public function next_payment() {
        return $this->hasOne('App\Models\LoanRepayment', 'loan_id')
            ->where('status', 0)
            ->orderBy('id', 'asc')
            ->withDefault();
    }

    /**
     * The single source of truth for "how much is left to clear this loan" —
     * principal + unpaid interest + unpaid penalty, taken from the actual
     * repayment schedule rather than re-derived from applied_amount/total_paid.
     * Every place in the app showing a loan's remaining balance should read
     * this instead of recomputing its own formula (see the divergence between
     * applied_amount-total_paid and the schedule sum that used to exist here).
     */
    public function getRemainingBalanceAttribute() {
        return (float) $this->repayments()->where('status', 0)->sum(DB::raw(LoanRepayment::amountDueSql()));
    }

    /**
     * Canonical "counts as disbursed" definition — Active, Completed or
     * Written Off (a written-off loan was still paid out).
     * Use this instead of re-deriving disbursed status independently
     * (previously one report counted any loan with a release_date regardless
     * of status, which could include cancelled loans).
     */
    public function scopeDisbursed(Builder $query) {
        // Qualified (loans.status) so it still works when the query joins
        // another table with a status column, e.g. members.
        return $query->whereIn($query->qualifyColumn('status'), [1, 2, self::WRITTEN_OFF]);
    }

    public function getFirstPaymentDateAttribute($value) {
        $date_format = get_date_format();
        return \Carbon\Carbon::parse($value)->format("$date_format");
    }

    public function getReleaseDateAttribute($value) {
        if ($value != null) {
            $date_format = get_date_format();
            return \Carbon\Carbon::parse($value)->format("$date_format");
        }
    }

    public function getApprovedDateAttribute($value) {
        if ($value != null) {
            $date_format = get_date_format();
            return \Carbon\Carbon::parse($value)->format("$date_format");
        }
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

    /**
     * The installments the loan calculator gives for this loan's product,
     * amount and first payment date. Approval saves these; a pending loan
     * shows them as the projected schedule.
     */
    public function calculateSchedule(): array {
        $product    = $this->loan_product;
        $calculator = new \App\Utilities\LoanCalculator(
            $this->applied_amount,
            $this->getRawOriginal('first_payment_date'),
            $product->interest_rate,
            $product->term,
            $product->term_period,
            $this->late_payment_penalties
        );

        $method = [
            'flat_rate'       => 'get_flat_rate',
            'fixed_rate'      => 'get_fixed_rate',
            'mortgage'        => 'get_mortgage',
            'one_time'        => 'get_one_time',
            'reducing_amount' => 'get_reducing_amount',
            'interest_only'   => 'get_interest_only',
        ][$product->interest_type] ?? null;

        $repayments = $method ? $calculator->$method() : [];

        return ['repayments' => $repayments, 'payable' => $calculator->payable_amount];
    }

}
