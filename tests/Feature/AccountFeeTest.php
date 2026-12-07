<?php
namespace Tests\Feature;

use App\Models\AccountFee;
use App\Models\Loan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountFeeTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private int $memberId;
    private int $accountId;
    private int $productId;
    private int $currencyId;

    protected function setUp(): void
    {
        parent::setUp();
        update_option('timezone', 'Africa/Kampala');
        update_option('account_creation_fee', 10000);
        $this->withoutMiddleware([\App\Http\Middleware\EnsureTwoFactorVerified::class, \App\Http\Middleware\EnforceAppVersion::class]);
        $this->admin = User::where('user_type', 'superadmin')->firstOrFail();

        $now = now();
        $this->currencyId = DB::table('currency')->insertGetId(['name' => 'UGT', 'exchange_rate' => 1, 'base_currency' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->memberId   = DB::table('members')->insertGetId(['first_name' => 'Fee', 'last_name' => 'Payer', 'member_no' => 'AF-1', 'created_at' => $now, 'updated_at' => $now]);
        $savingsProductId = DB::table('savings_products')->insertGetId(['name' => 'AF Savings', 'currency_id' => $this->currencyId, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->accountId  = DB::table('savings_accounts')->insertGetId(['account_number' => 'AF-SAV-1', 'member_id' => $this->memberId, 'savings_product_id' => $savingsProductId, 'status' => 1, 'opening_balance' => 0, 'created_at' => $now, 'updated_at' => $now]);
        // No product fees: payout = 500,000 less the 30% reserve (350,000), less the account fee if deducted.
        $this->productId  = DB::table('loan_products')->insertGetId(['name' => 'AF Product', 'minimum_amount' => 1, 'maximum_amount' => 99999999, 'late_payment_penalties' => 0, 'interest_rate' => 2.8, 'interest_type' => 'fixed_rate', 'term' => 2, 'term_period' => '+1 month', 'loan_application_fee' => 0, 'loan_application_fee_type' => 0, 'loan_processing_fee' => 0, 'loan_processing_fee_type' => 0, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function loan(string $code): int
    {
        return DB::table('loans')->insertGetId(['loan_id' => $code, 'loan_product_id' => $this->productId, 'borrower_id' => $this->memberId, 'first_payment_date' => now()->addMonth()->toDateString(), 'release_date' => now()->toDateString(), 'currency_id' => $this->currencyId, 'applied_amount' => 500000, 'late_payment_penalties' => 0, 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function approve(int $loanId, array $data = [])
    {
        return $this->actingAs($this->admin)->post("/admin/loans/approve/{$loanId}", $data + ['account_id' => $this->accountId]);
    }

    public function test_approval_needs_a_choice_when_the_fee_is_unpaid(): void
    {
        $loanId = $this->loan('AF-L1');
        $this->actingAs($this->admin)->get("/admin/loans/approve/{$loanId}")->assertOk()->assertSee('Not paid')->assertSee('account_fee_method', false);

        $this->approve($loanId)->assertSessionHas('error');
        $this->assertSame(0, (int) Loan::withoutGlobalScopes()->find($loanId)->status);
        $this->assertSame(0, AccountFee::count() - AccountFee::where('member_id', '!=', $this->memberId)->count());
    }

    public function test_deducted_fee_comes_off_the_payout_and_is_charged_only_once(): void
    {
        $first = $this->loan('AF-L1');
        $this->approve($first, ['account_fee_method' => 'deduct'])->assertSessionHas('success');

        $loan = Loan::withoutGlobalScopes()->find($first);
        $this->assertEquals(1, $loan->status);
        $this->assertEquals(10000, $loan->account_fee);
        $this->assertEquals(340000, DB::table('transactions')->where('loan_id', $first)->where('type', 'Loan')->value('amount'));
        $fee = AccountFee::where('member_id', $this->memberId)->sole();
        $this->assertSame(AccountFee::DEDUCTED, $fee->method);
        $this->assertSame($first, $fee->loan_id);

        // Next loan: already paid, so no choice needed and the full amount goes out.
        $second = $this->loan('AF-L2');
        $this->approve($second)->assertSessionHas('success');
        $this->assertEquals(0, Loan::withoutGlobalScopes()->find($second)->account_fee);
        $this->assertEquals(350000, DB::table('transactions')->where('loan_id', $second)->where('type', 'Loan')->value('amount'));
        $this->assertSame(1, AccountFee::where('member_id', $this->memberId)->count());
    }

    public function test_cash_fee_at_approval_keeps_the_full_payout(): void
    {
        $loanId = $this->loan('AF-L1');
        $this->approve($loanId, ['account_fee_method' => 'cash'])->assertSessionHas('success');

        $this->assertEquals(0, Loan::withoutGlobalScopes()->find($loanId)->account_fee);
        $this->assertEquals(350000, DB::table('transactions')->where('loan_id', $loanId)->where('type', 'Loan')->value('amount'));
        $this->assertSame(AccountFee::CASH, AccountFee::where('member_id', $this->memberId)->sole()->method);
    }

    public function test_cash_payment_recorded_from_the_member_page(): void
    {
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->actingAs($this->admin)->get("/admin/members/{$this->memberId}/account_fee/create", $ajax)->assertOk()->assertSee('Date Paid');

        $this->actingAs($this->admin)->post("/admin/members/{$this->memberId}/account_fee", ['amount' => 10000, 'paid_on' => '2026-11-18'], $ajax)
            ->assertJson(['result' => 'success']);
        $fee = AccountFee::where('member_id', $this->memberId)->sole();
        $this->assertSame('2026-11-18', $fee->paid_on->toDateString());

        // Can't pay twice.
        $this->actingAs($this->admin)->post("/admin/members/{$this->memberId}/account_fee", ['amount' => 10000, 'paid_on' => '2026-11-18'], $ajax)
            ->assertJson(['result' => 'error']);

        $this->actingAs($this->admin)->get("/admin/members/{$this->memberId}")->assertOk()->assertSee('Account Creation Fee')->assertSee('Paid');

        // Approval now needs no choice.
        $loanId = $this->loan('AF-L1');
        $this->approve($loanId)->assertSessionHas('success');
        $this->assertEquals(350000, DB::table('transactions')->where('loan_id', $loanId)->where('type', 'Loan')->value('amount'));
    }
    public function test_deleting_the_loan_undoes_a_fee_taken_from_its_payout_but_keeps_cash(): void
    {
        $deducted = $this->loan('AF-L1');
        $this->approve($deducted, ['account_fee_method' => 'deduct'])->assertSessionHas('success');
        $this->actingAs($this->admin)->delete("/admin/loans/{$deducted}")->assertRedirect();
        $this->assertSame(0, AccountFee::where('member_id', $this->memberId)->count());

        // Unpaid again, so the next approval asks again; this time it's cash.
        $cash = $this->loan('AF-L2');
        $this->approve($cash)->assertSessionHas('error');
        $this->approve($cash, ['account_fee_method' => 'cash'])->assertSessionHas('success');
        $this->actingAs($this->admin)->delete("/admin/loans/{$cash}")->assertRedirect();
        $fee = AccountFee::where('member_id', $this->memberId)->sole();
        $this->assertSame(AccountFee::CASH, $fee->method);
        $this->assertNull($fee->loan_id);
    }
}
