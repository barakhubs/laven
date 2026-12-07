<?php
namespace Tests\Feature;

use App\Models\{Loan, LoanPayment, LoanRepayment, SavingsAccount, Transaction, User};
use App\Services\{LoanPaymentRecorder, LoanRepaymentService};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class LoanOverpaymentTest extends TestCase
{
    use DatabaseTransactions;

    /** Raw balance (available balance also leaves out the 30% reserve, which unlocks on payoff). */
    private function balance(SavingsAccount $account): float
    {
        return (float) Transaction::where('savings_account_id', $account->id)->where('dr_cr', 'cr')->where('status', 2)->sum('amount')
            - (float) Transaction::where('savings_account_id', $account->id)->where('dr_cr', 'dr')->where('status', '!=', 1)->sum('amount');
    }

    private function loanWithAccount(): array
    {
        update_option('timezone', 'Africa/Kampala');
        $this->withoutMiddleware([\App\Http\Middleware\EnsureTwoFactorVerified::class]);
        $this->actingAs(User::where('user_type', 'superadmin')->firstOrFail());

        $loan    = Loan::withoutGlobalScopes()->where('status', 1)->whereHas('repayments', fn ($q) => $q->where('status', 0))->firstOrFail();
        $account = LoanPaymentRecorder::overpaymentAccount($loan);
        $this->assertNotNull($account, 'demo borrower needs a savings account in the loan currency');
        $owed    = LoanRepaymentService::arrears($loan, date('Y-m-d'))['owed']['total'];

        return [$loan, $account, $owed];
    }

    public function test_cash_overpayment_clears_the_loan_and_deposits_the_extra(): void
    {
        [$loan, $account, $owed] = $this->loanWithAccount();
        $before = $this->balance($account);

        $this->post(route('loan_payments.store'), [
            'loan_id' => $loan->id, 'paid_at' => date('Y-m-d'), 'account_id' => 'cash',
            'total_amount' => round($owed + 5000, 2),
        ])->assertRedirect()->assertSessionHas('success', fn ($msg) => str_contains($msg, 'more than the loan owed was added'));

        $payment = LoanPayment::withoutGlobalScopes()->where('loan_id', $loan->id)->latest('id')->firstOrFail();
        $this->assertEqualsWithDelta($owed, $payment->total_amount, 0.01);
        $this->assertEqualsWithDelta(5000, $payment->overpayment, 0.01);
        $this->assertEquals(2, $loan->fresh()->status);
        $this->assertFalse(LoanRepayment::withoutGlobalScopes()->where('loan_id', $loan->id)->where('status', 0)->exists());
        $this->assertEqualsWithDelta($before + 5000, $this->balance($account), 0.01);

        // Deleting the payment takes the deposit back too.
        $this->delete(route('loan_payments.destroy', $payment->id))->assertRedirect();
        $this->assertNull(Transaction::find($payment->overpayment_transaction_id));
        $this->assertEqualsWithDelta($before, $this->balance($account), 0.01);
        $this->assertEquals(1, $loan->fresh()->status);
    }

    public function test_overpayment_from_savings_only_debits_what_the_loan_owed(): void
    {
        [$loan, $account, $owed] = $this->loanWithAccount();
        Transaction::create([
            'trans_date' => now(), 'member_id' => $loan->borrower_id, 'savings_account_id' => $account->id,
            'amount' => $owed + 10000, 'dr_cr' => 'cr', 'type' => 'Deposit', 'method' => 'Manual', 'status' => 2,
            'description' => 'test', 'created_user_id' => auth()->id(),
        ]);
        $before = $this->balance($account);

        $payment = LoanPaymentRecorder::record($loan->id, round($owed + 3000, 2), date('Y-m-d'), $account->id, null, null);

        $this->assertEqualsWithDelta(3000, $payment->overpayment, 0.01);
        $this->assertNull($payment->overpayment_transaction_id);
        $this->assertEquals(2, $loan->fresh()->status);
        $this->assertEqualsWithDelta($before - $owed, $this->balance($account), 0.01);
        $this->assertStringContainsString('left in the client', LoanPaymentRecorder::overpaymentMessage($payment));
    }

    public function test_cash_overpayment_is_refused_without_a_savings_account(): void
    {
        [$loan, , $owed] = $this->loanWithAccount();
        SavingsAccount::where('member_id', $loan->borrower_id)->delete();

        $this->expectException(\InvalidArgumentException::class);
        LoanPaymentRecorder::record($loan->id, round($owed + 100, 2), date('Y-m-d'), 'cash', null, null);
    }
    public function test_deleting_the_loan_takes_back_the_extra_deposit(): void
    {
        [$loan, $account, $owed] = $this->loanWithAccount();
        $before = $this->balance($account);
        $this->post(route('loan_payments.store'), [
            'loan_id' => $loan->id, 'paid_at' => date('Y-m-d'), 'account_id' => 'cash',
            'total_amount' => round($owed + 5000, 2),
        ])->assertRedirect();
        $payment = LoanPayment::withoutGlobalScopes()->where('loan_id', $loan->id)->latest('id')->firstOrFail();
        $this->assertNotNull(Transaction::find($payment->overpayment_transaction_id));

        $this->delete(route('loans.destroy', $loan->id))->assertRedirect();
        $this->assertNull(Transaction::find($payment->overpayment_transaction_id));
    }
}
