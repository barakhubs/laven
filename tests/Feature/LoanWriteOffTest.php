<?php
namespace Tests\Feature;

use App\Models\{Loan, LoanPayment, LoanProduct, LoanRepayment, LoanWriteOff, Member, SavingsAccount, Transaction, User};
use App\Services\{LoanPaymentRecorder, LoanRepaymentService as S, LoanWriteOffService as W, LoanVerificationService};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Builds its own member, savings account and loan, so it runs on an empty
 * database as well as a copy of the live one.
 */
class LoanWriteOffTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private SavingsAccount $account;

    /**
     * An active 1,000,000 loan (4 monthly installments of 250,000 principal +
     * 25,000 interest, penalty 7,000/day each) with the first two 60 and 30
     * days late, and $savings on the linked account for the 30% reserve.
     */
    private function loan(float $savings = 300000, bool $reserve = true): Loan
    {
        update_option('timezone', 'Africa/Kampala');
        $this->withoutMiddleware([\App\Http\Middleware\EnsureTwoFactorVerified::class, \App\Http\Middleware\EnforceAppVersion::class]);
        $this->admin = User::where('user_type', 'superadmin')->firstOrFail();
        $this->actingAs($this->admin);

        $currencyId = DB::table('currency')->where('base_currency', 1)->value('id') ?? DB::table('currency')->value('id');

        $member = new Member();
        $member->first_name = 'Writeoff';
        $member->last_name  = 'Tester' . uniqid();
        $member->member_no  = 'WO' . random_int(100000, 999999);
        $member->status     = 1;
        $member->save();

        $savingsProductId = DB::table('savings_products')->insertGetId([
            'name' => 'WO Savings ' . uniqid(), 'currency_id' => $currencyId, 'status' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->account = new SavingsAccount();
        $this->account->account_number     = 'WOACC' . random_int(100000, 999999);
        $this->account->member_id          = $member->id;
        $this->account->savings_product_id = $savingsProductId;
        $this->account->opening_balance    = 0;
        $this->account->status             = 1;
        $this->account->save();

        if ($savings > 0) {
            $t = new Transaction();
            $t->trans_date = now()->subDays(90);
            $t->member_id = $member->id;
            $t->savings_account_id = $this->account->id;
            $t->amount = $savings;
            $t->dr_cr = 'cr';
            $t->type = 'Deposit';
            $t->method = 'Manual';
            $t->status = 2;
            $t->created_user_id = $this->admin->id;
            $t->save();
        }

        $product = new LoanProduct();
        $product->name = 'WO Product ' . uniqid();
        $product->minimum_amount = 1000;
        $product->maximum_amount = 10000000;
        $product->interest_rate = 10;
        $product->interest_type = 'flat_rate';
        $product->term = 4;
        $product->term_period = '+1 month';
        $product->late_payment_penalties = 2.8;
        $product->status = 1;
        $product->requires_savings_reserve = $reserve;
        $product->save();

        $loan = new Loan();
        $loan->loan_id = 'WO-' . random_int(100000, 999999);
        $loan->loan_product_id = $product->id;
        $loan->borrower_id = $member->id;
        $loan->currency_id = $currencyId;
        $loan->first_payment_date = Carbon::today()->subDays(60)->toDateString();
        $loan->release_date = Carbon::today()->subDays(90)->toDateString();
        $loan->applied_amount = 1000000;
        $loan->total_payable = 1100000;
        $loan->total_paid = 0;
        $loan->late_payment_penalties = 2.8;
        $loan->debit_account_id = $this->account->id;
        $loan->status = 1;
        $loan->approved_date = Carbon::today()->subDays(90)->toDateString();
        $loan->created_user_id = $this->admin->id;
        $loan->save();

        $dates = [Carbon::today()->subDays(60), Carbon::today()->subDays(30), Carbon::today()->addDays(1), Carbon::today()->addDays(31)];
        foreach ($dates as $i => $date) {
            $r = new LoanRepayment();
            $r->loan_id = $loan->id;
            $r->repayment_date = $date->toDateString();
            $r->amount_to_pay = 275000;
            $r->principal_amount = 250000;
            $r->interest = 25000;
            $r->penalty = 7000;
            $r->balance = 1000000 - 250000 * ($i + 1);
            $r->status = 0;
            $r->save();
        }

        return Loan::find($loan->id);
    }

    private function balance(): float
    {
        return (float) get_account_balance($this->account->id, $this->account->member_id);
    }

    public function test_reserve_pays_first_then_the_rest_is_written_off_and_penalty_stops(): void
    {
        $loan  = $this->loan();
        $today = date('Y-m-d');
        $owed  = S::arrears($loan, $today)['owed'];
        $this->assertEqualsWithDelta(1100000, $owed['principal'] + $owed['interest'], 0.01);
        $this->assertGreaterThan(0, $owed['penalty']);

        $plan = W::preview($loan);
        $this->assertEqualsWithDelta(300000, $plan['reserve']['applied'], 0.01);
        $this->assertEqualsWithDelta($owed['total'] - 300000, $plan['written_off']['total'], 0.01);
        $this->assertSame(2, $plan['overdue_count']);
        $this->assertSame(60, $plan['days_late']);

        $before   = (float) DB::table('transactions')->where('savings_account_id', $this->account->id)->where('dr_cr', 'cr')->sum('amount');
        $writeOff = W::apply($loan, 'Client left the country');
        $loan     = $loan->fresh();

        $this->assertSame(Loan::WRITTEN_OFF, (int) $loan->status);
        $this->assertEqualsWithDelta($plan['written_off']['total'], (float) $writeOff->amount, 0.01);
        $this->assertEqualsWithDelta($plan['written_off']['principal'] + $plan['written_off']['interest'] + $plan['written_off']['penalty'], (float) $writeOff->amount, 0.01);

        // The reserve came out of savings as a loan payment.
        $this->assertEqualsWithDelta(300000, (float) DB::table('transactions')->where('savings_account_id', $this->account->id)->where('dr_cr', 'dr')->sum('amount'), 0.01);
        $this->assertNotNull($writeOff->reserve_payment_id);
        $this->assertNull(LoanPayment::find($writeOff->reserve_payment_id)->write_off_id, 'the reserve is not a recovery');

        // What the loan owes now is exactly what was written off, and it no longer grows.
        $this->assertEqualsWithDelta((float) $writeOff->amount, S::arrears($loan, $today)['owed']['total'], 0.01);
        $this->assertEqualsWithDelta((float) $writeOff->amount, S::arrears($loan, Carbon::today()->addDays(90)->toDateString())['owed']['total'], 0.01);
        $this->assertEqualsWithDelta(0, $writeOff->recovered, 0.001);

        // Out of the active portfolio.
        $this->assertFalse(Loan::where('status', 1)->where('id', $loan->id)->exists());
        $this->assertSame(0.0, \App\Services\LoanReserveService::remaining($loan));
    }

    public function test_payments_after_a_write_off_are_recoveries_and_can_close_the_loan(): void
    {
        $loan     = $this->loan();
        $writeOff = W::apply($loan, 'Business collapsed');
        $today    = date('Y-m-d');

        $first = LoanPaymentRecorder::record($loan->id, 100000, $today, 'cash', null, 'Recovered from guarantor');
        $this->assertSame($writeOff->id, (int) $first->write_off_id);
        $this->assertSame(Loan::WRITTEN_OFF, (int) $loan->fresh()->status);
        $this->assertEqualsWithDelta(100000, $writeOff->fresh()->recovered, 0.01);
        $this->assertEqualsWithDelta((float) $writeOff->amount - 100000, $writeOff->fresh()->outstanding, 0.01);

        // Money came in, so it can't be undone any more.
        $this->assertNotNull(W::reverseBlocker($writeOff->fresh()));

        // The rest clears the loan: Completed, the write-off stays on record.
        $rest = S::arrears($loan->fresh(), $today)['owed']['total'];
        $last = LoanPaymentRecorder::record($loan->id, $rest, $today, 'cash', null, null);
        $this->assertSame(2, (int) $loan->fresh()->status);
        $this->assertEqualsWithDelta((float) $writeOff->amount, $writeOff->fresh()->recovered, 0.01);
        $this->assertNull($writeOff->fresh()->reversed_at);

        // Deleting that payment: owing again, so written off again (not active).
        $l = Loan::lockForUpdate()->find($loan->id);
        S::reverse($l, LoanPayment::find($last->id));
        $this->assertSame(Loan::WRITTEN_OFF, (int) $loan->fresh()->status);

        $check = LoanVerificationService::verify($loan->fresh(), $today);
        $this->assertEmpty(collect($check['issues'] ?? [])->where('severity', 'error')->all(), json_encode($check['issues'] ?? []));
    }

    public function test_reversing_puts_the_loan_back_as_if_it_had_never_been_written_off(): void
    {
        $loan    = $this->loan();
        $today   = date('Y-m-d');
        $owed    = S::arrears($loan, $today)['owed'];
        $later   = S::arrears($loan, Carbon::today()->addDays(10)->toDateString())['owed'];
        $balance = (float) DB::table('transactions')->where('savings_account_id', $this->account->id)->where('dr_cr', 'cr')->sum('amount');

        $writeOff = W::apply($loan, 'Mistake');
        $this->assertNull(W::reverseBlocker($writeOff));

        W::reverse(Loan::lockForUpdate()->find($loan->id), $writeOff, 'Wrong loan');
        $loan = $loan->fresh();

        $this->assertSame(1, (int) $loan->status);
        $this->assertNotNull($writeOff->fresh()->reversed_at);
        $this->assertNull($loan->activeWriteOff);
        // Reserve back in savings, no debit left.
        $this->assertEqualsWithDelta(0, (float) DB::table('transactions')->where('savings_account_id', $this->account->id)->where('dr_cr', 'dr')->sum('amount'), 0.01);
        $this->assertSame(0, LoanPayment::where('loan_id', $loan->id)->count());
        // Same debt as before, and penalty runs again.
        $this->assertEqualsWithDelta($owed['total'], S::arrears($loan, $today)['owed']['total'], 0.01);
        $this->assertEqualsWithDelta($later['total'], S::arrears($loan, Carbon::today()->addDays(10)->toDateString())['owed']['total'], 0.01);
        $this->assertSame(0, \App\Models\LoanPenaltyPause::where('loan_id', $loan->id)->count());

        // Can be written off again afterwards.
        $again = W::apply($loan, 'Now for real');
        $this->assertSame($again->id, $loan->fresh()->activeWriteOff->id);
    }

    public function test_reserve_payment_cannot_be_deleted_on_its_own(): void
    {
        $loan     = $this->loan();
        $writeOff = W::apply($loan, 'Absconded');

        $this->expectException(\InvalidArgumentException::class);
        S::reverse(Loan::lockForUpdate()->find($loan->id), LoanPayment::find($writeOff->reserve_payment_id));
    }

    public function test_refuses_when_the_reserve_covers_everything_or_the_loan_is_not_active(): void
    {
        $loan = $this->loan(5000000);
        // Pay everything but the last installment's 275,000, so the reserve covers the rest.
        $owed = S::arrears($loan, date('Y-m-d'))['owed']['total'];
        LoanPaymentRecorder::record($loan->id, $owed - 275000, date('Y-m-d'), 'cash', null, null);
        try {
            W::preview($loan->fresh());
            $this->fail('expected refusal');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('reserve covers everything', $e->getMessage());
        }

        $pending = $this->loan();
        $pending->status = 0;
        $pending->save();
        $this->expectException(\InvalidArgumentException::class);
        W::preview($pending);
    }

    public function test_no_reserve_product_writes_off_everything(): void
    {
        $loan = $this->loan(0, false);
        $owed = S::arrears($loan, date('Y-m-d'))['owed']['total'];
        $writeOff = W::apply($loan, 'No reserve');
        $this->assertEqualsWithDelta(0, (float) $writeOff->reserve_applied, 0.001);
        $this->assertNull($writeOff->reserve_payment_id);
        $this->assertEqualsWithDelta($owed, (float) $writeOff->amount, 0.01);
    }

    public function test_pages_and_report(): void
    {
        $loan = $this->loan();

        $this->get(route('loan_write_offs.create', $loan->id))->assertOk()->assertSee('Write Off Loan');

        $this->post(route('loan_write_offs.store', $loan->id), ['reason' => 'Gone'])->assertSessionHasErrors('confirm');
        $this->assertSame(1, (int) $loan->fresh()->status);

        $this->post(route('loan_write_offs.store', $loan->id), ['reason' => 'Gone', 'confirm' => 1])
            ->assertRedirect(route('loans.show', $loan->id));
        $this->assertSame(Loan::WRITTEN_OFF, (int) $loan->fresh()->status);

        $this->get(route('loans.show', $loan->id))->assertOk()->assertSee('Written Off')->assertSee('Reverse Write-Off');
        $this->get(route('reports.written_off_loans'))->assertOk()->assertSee($loan->loan_id);
        $this->get(route('loans.filter', 'written_off'))->assertOk();
        $this->get(route('loan_payments.create', ['loan_id' => $loan->id]))->assertOk()->assertSee($loan->loan_id);

        $writeOff = $loan->fresh()->activeWriteOff;
        $this->post(route('loan_write_offs.reverse', $writeOff->id), ['reversal_reason' => 'Wrong loan'])
            ->assertRedirect(route('loans.show', $loan->id));
        $this->assertSame(1, (int) $loan->fresh()->status);
    }

    public function test_left_out_of_collections_but_still_counted_as_disbursed_and_scores_worst(): void
    {
        $loan = $this->loan();
        $this->assertTrue(LoanRepayment::where('loan_id', $loan->id)->where('status', 0)->notWrittenOff()->exists());
        $member = Member::find($loan->borrower_id);
        $before = \App\Services\CreditScoreService::calculate($member->fresh());

        W::apply($loan, 'Gone');

        $this->assertFalse(LoanRepayment::where('loan_id', $loan->id)->where('status', 0)->notWrittenOff()->exists());
        $this->assertTrue(Loan::disbursed()->where('id', $loan->id)->exists());

        // Due payments page and overdue cron leave it out.
        $this->get(route('loans.due_payments', ['filter' => 'overdue']))->assertOk()->assertDontSee($loan->loan_id);
        \Illuminate\Support\Facades\Notification::fake();
        (new \App\Cronjobs\OverdueLoanNotification)();
        $this->assertNull(LoanRepayment::where('loan_id', $loan->id)->whereNotNull('overdue_notification')->first());

        // Guarantor-style blocks and the statement still see it.
        $this->get(route('loans.statement', [$loan->borrower_id, 'loan_id' => $loan->id]))->assertOk()->assertSee($loan->loan_id);

        $after = \App\Services\CreditScoreService::calculate($member->fresh());
        $this->assertSame(\App\Services\CreditScoreService::MIN_SCORE, $after['score']);
        $this->assertSame(1, $after['written_off_loans']);
        $this->assertGreaterThanOrEqual($after['score'], $before['score']);

        $this->assertEqualsWithDelta(0, (float) \App\Utilities\CreditScoreCalculator::recalculate($loan->fresh())->score, 0.001);
    }

    // ---- Edge cases -------------------------------------------------------

    /** A member with savings who guarantees $loan for $amount. */
    private function guarantor(Loan $loan, float $amount): array
    {
        $saved = $this->account;
        $other = $this->loan(500000);             // builds a member + funded account (and a loan we ignore)
        $guarantorAccount = $this->account;
        $this->account = $saved;
        DB::table('guarantors')->insert([
            'loan_id' => $loan->id, 'guarantor_type' => 'member', 'member_id' => $guarantorAccount->member_id,
            'savings_account_id' => $guarantorAccount->id, 'amount' => $amount, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$guarantorAccount, $other];
    }

    public function test_reserve_is_capped_by_what_the_savings_account_actually_holds(): void
    {
        $loan = $this->loan(120000);                 // reserve target 300,000, account holds 120,000
        $plan = W::preview($loan);
        $this->assertEqualsWithDelta(300000, $plan['reserve']['remaining'], 0.01);
        $this->assertEqualsWithDelta(120000, $plan['reserve']['applied'], 0.01);
        $writeOff = W::apply($loan, 'Partial reserve');
        $this->assertEqualsWithDelta(120000, (float) $writeOff->reserve_applied, 0.01);
        $this->assertEqualsWithDelta(0, $this->balance(), 0.01);
        $this->assertEqualsWithDelta($plan['owed']['total'] - 120000, (float) $writeOff->amount, 0.01);
    }

    public function test_guarantor_savings_stay_blocked_after_write_off_and_are_listed(): void
    {
        $loan = $this->loan();
        [$gAccount] = $this->guarantor($loan, 200000);
        $blocked = fn () => (float) get_blocked_balance($gAccount->id, $gAccount->member_id);
        $this->assertEqualsWithDelta(200000, $blocked(), 0.01);

        $plan = W::preview($loan);
        $this->assertCount(1, $plan['guarantors']);
        $this->get(route('loan_write_offs.create', $loan->id))->assertOk()->assertSee('Guaranteed savings stay blocked');

        W::apply($loan, 'Guarantor to pay');
        $this->assertEqualsWithDelta(200000, $blocked(), 0.01, 'guarantee still blocked while written off');

        // Once fully recovered (Completed), the block lifts as for any paid loan.
        LoanPaymentRecorder::record($loan->id, S::arrears($loan->fresh(), date('Y-m-d'))['owed']['total'], date('Y-m-d'), 'cash', null, null);
        $this->assertEqualsWithDelta(0, $blocked(), 0.01);
    }

    public function test_recovery_paid_from_savings_and_cash_overpayment(): void
    {
        $loan     = $this->loan();
        $writeOff = W::apply($loan, 'Recovery paths');
        // New money lands on the client's account; recovery debits it.
        $t = new Transaction();
        $t->trans_date = now(); $t->member_id = $loan->borrower_id; $t->savings_account_id = $this->account->id;
        $t->amount = 80000; $t->dr_cr = 'cr'; $t->type = 'Deposit'; $t->method = 'Manual'; $t->status = 2; $t->created_user_id = $this->admin->id;
        $t->save();
        $this->assertEqualsWithDelta(80000, $this->balance(), 0.01, 'no reserve is locked on a written-off loan');

        $fromSavings = LoanPaymentRecorder::record($loan->id, 80000, date('Y-m-d'), $this->account->id, null, null);
        $this->assertSame($writeOff->id, (int) $fromSavings->write_off_id);
        $this->assertEqualsWithDelta(0, $this->balance(), 0.01);

        // Cash more than what's left: the loan closes, the extra goes to savings and isn't counted as recovered.
        $rest  = S::arrears($loan->fresh(), date('Y-m-d'))['owed']['total'];
        $extra = LoanPaymentRecorder::record($loan->id, $rest + 10000, date('Y-m-d'), 'cash', null, null);
        $this->assertEqualsWithDelta(10000, (float) $extra->overpayment, 0.01);
        $this->assertSame(2, (int) $loan->fresh()->status);
        $this->assertEqualsWithDelta((float) $writeOff->amount, $writeOff->fresh()->recovered, 0.01);
        $this->assertEqualsWithDelta(0, $writeOff->fresh()->outstanding, 0.01);
        $this->assertEqualsWithDelta(10000, $this->balance(), 0.01);
    }

    public function test_recovery_through_the_web_form_and_the_admin_app(): void
    {
        $loan     = $this->loan();
        $writeOff = W::apply($loan, 'Web and app');

        $this->post('/admin/loan_payments', ['loan_id' => $loan->id, 'paid_at' => date('Y-m-d'), 'total_amount' => 30000, 'account_id' => 'cash'])
            ->assertRedirect();
        $this->assertEqualsWithDelta(30000, $writeOff->fresh()->recovered, 0.01);

        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/admin/loans/{$loan->id}/repayments", ['paid_at' => date('Y-m-d'), 'total_amount' => 20000, 'account_id' => 'cash'])
            ->assertSuccessful();
        $this->assertEqualsWithDelta(50000, $writeOff->fresh()->recovered, 0.01);
        $this->assertSame(2, LoanPayment::where('write_off_id', $writeOff->id)->count());
        $this->assertSame(Loan::WRITTEN_OFF, (int) $loan->fresh()->status);
    }

    public function test_client_sees_it_as_active_and_can_still_get_payment_details(): void
    {
        $loan   = $this->loan();
        W::apply($loan, 'Client view');
        $member = Member::find($loan->borrower_id);
        $member->nin = 'CM' . random_int(10000000, 99999999) . 'ABCD';
        $member->save();

        \Laravel\Sanctum\Sanctum::actingAs($this->admin);
        $headers = ['X-Client-Id' => $loan->borrower_id, 'Accept' => 'application/json'];
        $list = $this->getJson('/api/v1/loans?status=active', $headers)->assertOk();
        $row  = collect($list->json('data'))->firstWhere('id', $loan->id) ?? collect($list->json('data.loans'))->firstWhere('id', $loan->id);
        $this->assertNotNull($row, $list->getContent());
        $this->assertSame('Active', $row['status']);
        $this->getJson("/api/v1/loans/{$loan->id}/how-to-pay", $headers)->assertOk();
        $this->assertStringNotContainsString('Written', $this->getJson("/api/v1/loans/{$loan->id}", $headers)->assertOk()->getContent());
    }

    public function test_only_super_admins_can_write_off_or_reverse(): void
    {
        $loan  = $this->loan();
        $staff = $this->admin->replicate(['email']);
        $staff->email = 'staff' . uniqid() . '@laven.test';
        $staff->user_type = 'user';
        $staff->save();

        $this->actingAs($staff);
        // The superadmin middleware sends others back with "Permission denied".
        $this->get(route('loan_write_offs.create', $loan->id))->assertRedirect()->assertSessionHas('error');
        $this->post(route('loan_write_offs.store', $loan->id), ['reason' => 'x', 'confirm' => 1])->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, (int) $loan->fresh()->status);

        $this->actingAs($this->admin);
        $writeOff = W::apply($loan, 'By admin');
        $this->actingAs($staff);
        $this->post(route('loan_write_offs.reverse', $writeOff->id), ['reversal_reason' => 'x'])->assertSessionHas('error');
        $this->get(route('reports.written_off_loans'))->assertSessionHas('error');
        $this->assertNull($writeOff->fresh()->reversed_at);
        $this->assertSame(Loan::WRITTEN_OFF, (int) $loan->fresh()->status);
    }

    public function test_validation_and_double_write_off(): void
    {
        $loan = $this->loan();
        $this->post(route('loan_write_offs.store', $loan->id), ['reason' => '', 'confirm' => 1])->assertSessionHasErrors('reason');
        $this->post(route('loan_write_offs.reverse', 999999), ['reversal_reason' => 'x'])->assertNotFound();

        $this->post(route('loan_write_offs.store', $loan->id), ['reason' => 'first', 'confirm' => 1]);
        $this->post(route('loan_write_offs.store', $loan->id), ['reason' => 'again', 'confirm' => 1])->assertSessionHas('error');
        $this->assertSame(1, LoanWriteOff::where('loan_id', $loan->id)->count());
        $this->get(route('loan_write_offs.create', $loan->id))->assertRedirect(route('loans.show', $loan->id));

        $writeOff = LoanWriteOff::where('loan_id', $loan->id)->first();
        $this->post(route('loan_write_offs.reverse', $writeOff->id), ['reversal_reason' => ''])->assertSessionHasErrors('reversal_reason');
        $this->post(route('loan_write_offs.reverse', $writeOff->id), ['reversal_reason' => 'oops']);
        $this->post(route('loan_write_offs.reverse', $writeOff->id), ['reversal_reason' => 'twice'])->assertSessionHas('error');
        $this->assertSame(1, (int) $loan->fresh()->status);
    }

    public function test_reschedule_grace_and_reserve_are_not_offered_on_a_written_off_loan(): void
    {
        $loan = $this->loan();
        // Written off yesterday, so the penalty stop is in force today.
        W::apply($loan, 'Locked down', Carbon::yesterday()->toDateString());

        $this->get(route('loans.reschedule', $loan->id))->assertRedirect(route('loans.show', $loan->id));
        $this->get(route('grace_periods.create', $loan->id))->assertRedirect();
        $this->post(route('loans.apply_reserve', $loan->id))->assertSessionHas('error');
        $page = $this->get(route('loans.show', $loan->id))->assertOk();
        $page->assertDontSee('Reschedule Loan')->assertDontSee('Add Grace Period')->assertDontSee('>Write Off<', false)
            ->assertSee('Record Recovery')->assertSee('Written off: no more penalty');
    }

    public function test_payments_and_penalty_settled_before_the_write_off_are_kept(): void
    {
        $loan  = $this->loan();
        $today = date('Y-m-d');
        $paid  = LoanPaymentRecorder::record($loan->id, 200000, Carbon::today()->subDays(20)->toDateString(), 'cash', null, 'Before');
        $owed  = S::arrears($loan->fresh(), $today)['owed']['total'];

        $writeOff = W::apply($loan->fresh(), 'After a part payment');
        $this->assertEqualsWithDelta($owed - (float) $writeOff->reserve_applied, (float) $writeOff->amount, 0.01);
        $this->assertNull(LoanPayment::find($paid->id)->write_off_id, 'earlier payment is not a recovery');

        W::reverse(Loan::lockForUpdate()->find($loan->id), $writeOff, 'Undo');
        $this->assertNotNull(LoanPayment::find($paid->id), 'earlier payment survives the reversal');
        $this->assertEqualsWithDelta($owed, S::arrears($loan->fresh(), $today)['owed']['total'], 0.01);
    }

    public function test_reserve_transaction_cannot_be_deleted_from_transactions(): void
    {
        $loan     = $this->loan();
        $writeOff = W::apply($loan, 'Tx guard');
        $txId     = LoanPayment::find($writeOff->reserve_payment_id)->transaction_id;
        $this->delete('/admin/transactions/' . $txId)->assertSessionHas('error');
        $this->assertNotNull(Transaction::find($txId));
    }

    public function test_reminders_lists_and_summaries_leave_it_out(): void
    {
        $loan = $this->loan();
        // An installment due in 2 days so the upcoming reminder would pick it.
        $soon = LoanRepayment::where('loan_id', $loan->id)->where('status', 0)->orderBy('id')->skip(2)->first();
        $soon->repayment_date = Carbon::today()->addDays(2)->toDateString();
        $soon->save();
        W::apply($loan, 'Quiet');

        \Illuminate\Support\Facades\Notification::fake();
        (new \App\Cronjobs\UpcommingLoanNotification)();
        (new \App\Cronjobs\OverdueLoanNotification)();
        $this->assertSame(0, LoanRepayment::where('loan_id', $loan->id)->where(fn ($q) => $q->whereNotNull('upcomming_notification')->orWhereNotNull('overdue_notification'))->count());

        foreach ([['loans.due_payments', ['filter' => 'week']], ['loans.due_payments', ['filter' => 'overdue']], ['loans.upcoming_loan_repayments', []], ['reports.loan_due_report', []]] as [$route, $q]) {
            $this->get(route($route, $q))->assertOk()->assertDontSee($loan->loan_id);
        }
        foreach (['/dashboard', '/admin/reports/financial_summary', '/admin/loan_officers', '/admin/reports/credit_score_report', route('members.show', $loan->borrower_id)] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get(route('members.show', $loan->borrower_id))->assertSee('Written Off');
        $this->get(route('loans.filter', 'written_off'))->assertOk();
        $this->postJson('/admin/loans/get_table_data', ['status' => 4, 'draw' => 1, 'start' => 0, 'length' => 50])->assertOk()->assertSee($loan->loan_id);
    }

    public function test_report_date_filter_and_officer_grouping(): void
    {
        $loan = $this->loan();
        W::apply($loan, 'Old one', Carbon::today()->subDays(5)->toDateString());
        $this->get(route('reports.written_off_loans', ['date1' => date('Y-m-d')]))->assertOk()->assertDontSee($loan->loan_id);
        $this->get(route('reports.written_off_loans', ['date1' => Carbon::today()->subDays(10)->toDateString(), 'date2' => date('Y-m-d')]))->assertOk()->assertSee($loan->loan_id);
        $this->get(route('reports.written_off_loans', ['group' => 'branch']))->assertOk()->assertSee('By branch');
    }

    public function test_credit_score_after_full_recovery(): void
    {
        $loan   = $this->loan();
        W::apply($loan, 'Scored');
        LoanPaymentRecorder::record($loan->id, S::arrears($loan->fresh(), date('Y-m-d'))['owed']['total'], date('Y-m-d'), 'cash', null, null);
        $score = \App\Services\CreditScoreService::calculate(Member::find($loan->borrower_id));
        $this->assertSame(0, $score['completed_loans'], 'no completed bonus for a loan paid only after write-off');
        $this->assertSame(0, $score['written_off_loans']);
        $this->assertNotNull(collect($score['breakdown'])->firstWhere('type', 'written_off_recovered'));
        $this->assertGreaterThan(\App\Services\CreditScoreService::MIN_SCORE - 1, $score['score']);
    }

    public function test_figures_check_out_after_write_off_and_recoveries(): void
    {
        $loan = $this->loan();
        LoanPaymentRecorder::record($loan->id, 150000, Carbon::today()->subDays(10)->toDateString(), 'cash', null, null);
        W::apply($loan->fresh(), 'Verify');
        LoanPaymentRecorder::record($loan->id, 40000, date('Y-m-d'), 'cash', null, null);
        $check = LoanVerificationService::verify($loan->fresh(), date('Y-m-d'));
        $this->assertEmpty(collect($check['issues'] ?? [])->where('severity', 'error')->all(), json_encode($check['issues'] ?? []));
        $this->assertTrue(collect($check['checks'])->every('ok'), json_encode($check['checks']));
    }
    public function test_deleting_a_written_off_loan_removes_its_write_off(): void
    {
        $loan = $this->loan();
        $this->actingAs($this->admin)->post("/admin/loans/{$loan->id}/write_off", ['reason' => 'Gone', 'confirm' => 1])->assertSessionHas('success');
        $this->assertSame(1, LoanWriteOff::where('loan_id', $loan->id)->count());

        $this->actingAs($this->admin)->delete("/admin/loans/{$loan->id}")->assertRedirect();
        $this->assertSame(0, LoanWriteOff::where('loan_id', $loan->id)->count());
        $this->assertSame(0, \App\Models\LoanPenaltyPause::where('loan_id', $loan->id)->count());
        $this->actingAs($this->admin)->get('/admin/reports/written_off_loans')->assertOk();
    }
}
