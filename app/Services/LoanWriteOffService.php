<?php

namespace App\Services;

use App\Models\Guarantor;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\LoanPenaltyPause;
use App\Models\LoanRepayment;
use App\Models\LoanWriteOff;
use App\Models\Transaction;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Writing a loan off: the business stops counting it as an asset because it
 * doesn't expect to be paid. It is an accounting decision, not
 * forgiveness: the client still owes everything. Always a deliberate,
 * recorded action by a Super Admin.
 *
 * What happens:
 *  1. The 30% reserve pays first. Once a loan isn't active its reserve is no
 *     longer locked, so it would go back to the client; instead whatever
 *     the linked savings account can pay of it goes onto the loan (oldest
 *     installment first, like any payment).
 *  2. What is still owed is written off: the loan's status becomes
 *     Written Off (4), so it drops out of the active portfolio, PAR, due
 *     lists, reminders and officers' arrears.
 *  3. Late penalty stops: from the day after the write-off no more accrues
 *     (an open-ended penalty pause on the open installments). What had
 *     accrued by then stays owed.
 *
 * The installments stay open, so payments can still be taken. Those are
 * recoveries (loan_payments.write_off_id). If they clear the loan it
 * becomes Completed and the write-off stays on record.
 *
 * A write-off can be reversed (a mistake) as long as nothing has been
 * recovered: the reserve payment is undone, the penalty stop removed (so
 * penalty is as if it had never been written off) and the loan is active
 * again.
 *
 * Run apply() / reverse() inside a DB transaction with the loan row locked.
 */
class LoanWriteOffService
{
    /**
     * What writing the loan off on $asOf would do, without saving anything.
     * Throws InvalidArgumentException (message fit for the user) if it
     * can't be written off.
     */
    public static function preview(Loan $loan, $asOf = null): array
    {
        $asOf = Carbon::parse($asOf ?? date('Y-m-d'))->startOfDay();

        if ($loan->status != 1) {
            throw new InvalidArgumentException(_lang('Only active loans can be written off.'));
        }

        $arrears = LoanRepaymentService::arrears($loan, $asOf->toDateString());
        $owed    = $arrears['owed'];
        if ($owed['total'] <= LoanRepaymentService::EPSILON) {
            throw new InvalidArgumentException(_lang('This loan owes nothing, so there is nothing to write off.'));
        }

        $usable  = LoanReserveService::usable($loan);
        $reserve = round(min($usable, $owed['total']), 2);
        if ($owed['total'] - $reserve <= LoanRepaymentService::EPSILON) {
            throw new InvalidArgumentException(_lang('The 30% reserve covers everything this loan owes. Apply the reserve to close it instead.'));
        }

        // Where the reserve goes (oldest installment first), and so what is left.
        $plan    = LoanRepaymentService::plan($arrears['installments'], $reserve);
        $covered = ['penalty' => 0, 'interest' => 0, 'principal' => 0];
        foreach ($plan['lines'] as $line) {
            foreach ($covered as $key => $sum) {
                $covered[$key] = round($sum + $line[$key], 2);
            }
        }
        $writtenOff = [
            'principal' => round($owed['principal'] - $covered['principal'], 2),
            'interest'  => round($owed['interest'] - $covered['interest'], 2),
            'penalty'   => round($owed['penalty'] - $covered['penalty'], 2),
        ];
        $writtenOff['total'] = round(array_sum($writtenOff), 2);

        $overdue  = collect($arrears['installments'])->where('overdue', true);
        $reserveStatus = LoanReserveService::status($loan, $asOf->toDateString());

        return [
            'as_of'          => $asOf->toDateString(),
            'owed'           => $owed,
            'installments'   => count($arrears['installments']),
            'overdue_count'  => $overdue->count(),
            'days_late'      => (int) $overdue->max('days_late'),
            // Interest on installments not yet due: scheduled, not yet earned.
            'interest_not_due' => round(collect($arrears['installments'])->where('overdue', false)->sum('interest'), 2),
            'reserve'        => [
                'required'  => $reserveStatus['required'],
                'target'    => $reserveStatus['target'],
                'remaining' => $reserveStatus['remaining'],
                'available' => $reserveStatus['available'],
                'applied'   => $reserve,
                'covered'   => $covered,
            ],
            'written_off'    => $writtenOff,
            'last_payment'   => LoanPayment::where('loan_id', $loan->id)->orderByDesc('paid_at')->orderByDesc('id')->first(),
            'guarantors'     => Guarantor::with(['member', 'savingsAccount'])->where('loan_id', $loan->id)->get(),
        ];
    }

    /** Write the loan off as preview() describes and record it. */
    public static function apply(Loan $loan, string $reason, $asOf = null): LoanWriteOff
    {
        $asOf   = Carbon::parse($asOf ?? date('Y-m-d'))->startOfDay();
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException(_lang('A reason is required.'));
        }

        LoanRepayment::withoutGlobalScopes()->where('loan_id', $loan->id)->where('status', 0)->lockForUpdate()->get();
        $plan = self::preview($loan, $asOf);

        // 1. The reserve pays first, as a normal payment from the linked account.
        $reservePayment = null;
        if ($plan['reserve']['applied'] > 0) {
            $debit                     = new Transaction();
            $debit->trans_date         = now();
            $debit->member_id          = $loan->borrower_id;
            $debit->savings_account_id = $loan->debit_account_id;
            $debit->amount             = $plan['reserve']['applied'];
            $debit->dr_cr              = 'dr';
            $debit->type               = 'Loan_Repayment';
            $debit->method             = LoanReserveService::METHOD;
            $debit->status             = 2;
            $debit->note               = _lang('Loan Repayment');
            $debit->description        = _lang('30% loan reserve applied before write-off');
            $debit->created_user_id    = auth()->id();
            $debit->branch_id          = $loan->borrower->branch_id;
            $debit->loan_id            = $loan->id;
            $debit->save();

            // No pause after it: the write-off stops penalty anyway.
            $reservePayment = LoanRepaymentService::apply($loan, $plan['reserve']['applied'], $asOf->toDateString(), null, [
                'remarks'        => _lang('30% loan reserve applied before write-off'),
                'transaction_id' => $debit->id,
            ], null, false);
        }

        // 2. Penalty stops from tomorrow on everything still open.
        $open = LoanRepayment::withoutGlobalScopes()->where('loan_id', $loan->id)->where('status', 0)->pluck('id');

        $pause                  = new LoanPenaltyPause();
        $pause->loan_id         = $loan->id;
        $pause->type            = LoanPenaltyPause::WRITE_OFF;
        $pause->starts_on       = $asOf->copy()->addDay()->toDateString();
        $pause->ends_on         = LoanPenaltyPause::OPEN_ENDED;
        $pause->reason          = $reason;
        $pause->created_user_id = auth()->id();
        $pause->save();
        $pause->repayments()->attach($open->all());

        // 3. The record, and the loan's new status.
        $writeOff = LoanWriteOff::create([
            'loan_id'               => $loan->id,
            'written_off_on'        => $asOf->toDateString(),
            'reason'                => $reason,
            'owed_principal'        => $plan['owed']['principal'],
            'owed_interest'         => $plan['owed']['interest'],
            'owed_penalty'          => $plan['owed']['penalty'],
            'reserve_applied'       => $plan['reserve']['applied'],
            'reserve_payment_id'    => $reservePayment?->id,
            'principal'             => $plan['written_off']['principal'],
            'interest'              => $plan['written_off']['interest'],
            'penalty'               => $plan['written_off']['penalty'],
            'amount'                => $plan['written_off']['total'],
            'loan_penalty_pause_id' => $pause->id,
            'created_user_id'       => auth()->id(),
        ]);

        $loan->status = Loan::WRITTEN_OFF;
        $loan->save();

        return $writeOff;
    }

    /** Why $writeOff can't be reversed, or null if it can. */
    public static function reverseBlocker(LoanWriteOff $writeOff, ?Loan $loan = null): ?string
    {
        $loan ??= $writeOff->loan;
        if ($writeOff->isReversed()) {
            return _lang('This write-off has already been reversed.');
        }
        if ($loan->status != Loan::WRITTEN_OFF) {
            return _lang('Only a loan that is still written off can be restored.');
        }
        if (LoanPayment::withoutGlobalScopes()->where('write_off_id', $writeOff->id)->exists()) {
            return _lang('Money has been recovered on this loan since it was written off, so the write-off can no longer be reversed.');
        }

        return null;
    }

    /**
     * Undo a write-off made by mistake: the loan is active again, exactly as
     * if it had never been written off (the reserve payment is undone and
     * penalty counts for the days since).
     */
    public static function reverse(Loan $loan, LoanWriteOff $writeOff, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException(_lang('A reason is required.'));
        }
        if ($blocker = self::reverseBlocker($writeOff, $loan)) {
            throw new InvalidArgumentException($blocker);
        }

        if ($writeOff->loan_id != $loan->id) {
            throw new InvalidArgumentException(_lang('This write-off is not for this loan.'));
        }

        // Reversed first, so undoing the reserve payment is allowed and the
        // loan comes back as active.
        $writeOff->reversed_at     = now();
        $writeOff->reversed_by     = auth()->id();
        $writeOff->reversal_reason = $reason;
        $writeOff->save();

        if ($writeOff->reserve_payment_id && $payment = LoanPayment::withoutGlobalScopes()->find($writeOff->reserve_payment_id)) {
            $transaction = $payment->transaction_id ? Transaction::find($payment->transaction_id) : null;
            LoanRepaymentService::reverse($loan, $payment);
            // The payment is gone, so deleting its transaction reverses nothing twice.
            $transaction?->delete();
        }

        LoanPenaltyPause::where('id', $writeOff->loan_penalty_pause_id)->get()->each->delete();

        $loan->status = 1;
        $loan->save();
    }
}
