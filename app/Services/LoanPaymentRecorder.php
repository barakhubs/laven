<?php

namespace App\Services;

use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\SavingsAccount;
use App\Models\Transaction;
use App\Notifications\LoanPaymentReceived;
use App\Utilities\CreditScoreCalculator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Records a loan repayment exactly as the admin "Add Repayment" form does, for the web form
 * and the mobile admin app alike: debits savings when paid from an account, spreads the amount
 * over the open installments (LoanRepaymentService), then rescoring and the client's notice.
 *
 * An amount bigger than what the loan still owes clears the loan and the extra stays with the
 * client: paid from savings, only what the loan owed is debited; paid in cash, the extra is
 * deposited on their savings account (overpaymentAccount). The payment records it in
 * `overpayment` so the caller can tell the user.
 */
class LoanPaymentRecorder
{
    /**
     * The savings account a cash overpayment on $loan goes to: the loan's linked account,
     * else the borrower's first account in the loan's currency. null if they have none.
     */
    public static function overpaymentAccount(Loan $loan): ?SavingsAccount
    {
        $accounts = SavingsAccount::with('savings_type')->where('member_id', $loan->borrower_id)->orderBy('id')->get();

        return $accounts->firstWhere('id', $loan->debit_account_id)
            ?? $accounts->first(fn ($a) => $a->savings_type && $a->savings_type->currency_id == $loan->currency_id);
    }

    /** What the user is told about an overpayment, or null if there was none. */
    public static function overpaymentMessage(LoanPayment $payment): ?string
    {
        if ($payment->overpayment <= LoanRepaymentService::EPSILON) {
            return null;
        }

        $amount = decimalPlace($payment->overpayment, currency($payment->loan->currency->name));
        if ($payment->overpayment_transaction_id) {
            $account = Transaction::find($payment->overpayment_transaction_id)?->account;

            return $amount . ' ' . _lang('more than the loan owed was added to the client\'s savings account') . ($account ? ' ' . $account->account_number : '') . '.';
        }

        return $amount . ' ' . _lang('more than the loan owed was left in the client\'s savings account (only what the loan owed was taken).');
    }

    /**
     * @param  string|int  $accountId  a savings account id of the borrower, or 'cash'
     * @param  float|null  $penaltyCharge  penalty to charge; less than accrued waives the rest
     * @param  float|null  $interestCharge  interest to charge on an early payoff; less than owed waives the rest
     * @param  bool  $allowPause  false = penalty runs on at once, no pause after a qualifying payment (super admin only)
     * @throws InvalidArgumentException with a message fit to show the user
     */
    public static function record($loanId, float $amount, string $paidAt, $accountId, ?float $penaltyCharge, ?string $remarks, ?float $interestCharge = null, bool $allowPause = true): LoanPayment
    {
        $amount = round($amount, 2);

        DB::beginTransaction();

        try {
            // lockForUpdate holds the loan row for this transaction, so two payments on the
            // same loan can't both read the same total_paid and overwrite each other.
            $loan = Loan::lockForUpdate()->find($loanId);
            if (! $loan) {
                throw new InvalidArgumentException(_lang('Invalid loan selected for this domain'));
            }

            // Anything beyond what clears the loan is the client's extra.
            $plan   = LoanRepaymentService::plan(LoanRepaymentService::arrears($loan, $paidAt, true)['installments'], $amount, $penaltyCharge, $interestCharge);
            $extra  = ! empty($plan['lines']) && $plan['unallocated'] > LoanRepaymentService::EPSILON ? $plan['unallocated'] : 0;
            $toLoan = round($amount - $extra, 2);

            $extraAccount = null;
            if ($extra > 0 && $accountId == 'cash') {
                $extraAccount = self::overpaymentAccount($loan);
                if (! $extraAccount) {
                    throw new InvalidArgumentException(_lang('Amount is more than the loan still owes') . ' (' . decimalPlace($toLoan) . ') ' . _lang('and the client has no savings account in this currency to keep the extra.'));
                }
            }

            $debit = null;
            if ($accountId != 'cash') {
                $account = SavingsAccount::where('id', $accountId)
                    ->where('member_id', $loan->borrower_id)
                    ->first();

                if (! $account) {
                    throw new InvalidArgumentException(_lang('Invalid account !'));
                }

                if (get_account_balance($accountId, $loan->borrower_id) < $toLoan) {
                    throw new InvalidArgumentException(_lang('Insufficient balance !'));
                }

                $debit                     = new Transaction();
                $debit->trans_date         = now();
                $debit->member_id          = $loan->borrower_id;
                $debit->savings_account_id = $accountId;
                $debit->amount             = $toLoan;
                $debit->dr_cr              = 'dr';
                $debit->type               = 'Loan_Repayment';
                $debit->method             = 'Manual';
                $debit->status             = 2;
                $debit->note               = _lang('Loan Repayment');
                $debit->description        = _lang('Loan Repayment');
                $debit->created_user_id    = auth()->id();
                $debit->branch_id          = $loan->borrower->branch_id;
                $debit->loan_id            = $loan->id;
                $debit->save();
            }

            $payment = LoanRepaymentService::apply($loan, $toLoan, $paidAt, $penaltyCharge, [
                'remarks'        => $remarks,
                'transaction_id' => $debit?->id,
                'overpayment'    => $extra,
            ], $interestCharge, $allowPause || ! auth()->user()?->isSuperAdmin());

            if ($extraAccount) {
                $credit                     = new Transaction();
                $credit->trans_date         = now();
                $credit->member_id          = $loan->borrower_id;
                $credit->savings_account_id = $extraAccount->id;
                $credit->amount             = $extra;
                $credit->dr_cr              = 'cr';
                $credit->type               = 'Deposit';
                $credit->method             = 'Manual';
                $credit->status             = 2;
                $credit->note               = _lang('Extra paid on loan') . ' ' . $loan->loan_id;
                $credit->description        = _lang('Extra paid on loan') . ' ' . $loan->loan_id;
                $credit->created_user_id    = auth()->id();
                $credit->branch_id          = $loan->borrower->branch_id;
                $credit->save();

                $payment->overpayment_transaction_id = $credit->id;
                $payment->save();
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        CreditScoreCalculator::recalculate($loan);

        try {
            $payment->member->notify(new LoanPaymentReceived($payment));
        } catch (\Exception $e) {
        }

        return $payment;
    }
}
