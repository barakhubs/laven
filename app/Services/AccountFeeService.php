<?php

namespace App\Services;

use App\Models\AccountFee;
use App\Models\Loan;
use App\Models\Member;
use Carbon\Carbon;

/**
 * Account creation fee: every member pays it once before getting a loan,
 * either in cash or withheld from the loan payout at approval. The amount
 * is the "account_creation_fee" setting (0 turns the requirement off).
 */
class AccountFeeService
{
    public static function amount(): float
    {
        return round(max(0, (float) get_option('account_creation_fee', 10000)), 2);
    }

    public static function paid(int $memberId): ?AccountFee
    {
        return AccountFee::where('member_id', $memberId)->first();
    }

    /** Fee still to collect from this loan's borrower at approval (0 = none). */
    public static function dueOnApproval(Loan $loan): float
    {
        return self::paid($loan->borrower_id) ? 0 : self::amount();
    }

    public static function record(int $memberId, float $amount, string $method, $paidOn, ?int $loanId = null, ?string $note = null): AccountFee
    {
        return AccountFee::create([
            'member_id'       => $memberId,
            'amount'          => round($amount, 2),
            'paid_on'         => Carbon::parse($paidOn)->toDateString(),
            'method'          => $method,
            'loan_id'         => $loanId,
            'note'            => $note,
            'created_user_id' => auth()->id(),
        ]);
    }

    /**
     * Fee income between two dates (lifetime without dates). The fee is
     * charged in the base currency, so other currencies have none.
     */
    public static function income($currencyId, ?Carbon $from = null, ?Carbon $to = null): float
    {
        // Base currency only, and not part of the emergency-loan portal's figures.
        if ((int) $currencyId !== (int) base_currency_id()
            || (app()->bound('loan_domain_scope') && app('loan_domain_scope') === 'emergency')) {
            return 0;
        }

        return (float) AccountFee::when($from && $to, fn ($q) => $q->whereBetween('paid_on', [$from->toDateString(), $to->toDateString()]))
            ->sum('amount');
    }
}
