<?php

namespace Tests\Feature;

use App\Models\Loan;
use App\Models\LoanProduct;
use App\Models\LoanRepayment;
use App\Models\Member;
use App\Models\User;
use App\Services\LoanRepaymentService;
use App\Services\LoanRescheduleService;
use App\Services\LoanScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LoanSchedulePrintTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private LoanProduct $product;

    private int $account;

    /** A client with a savings account, and a 6-month product with the 30% savings. */
    private function setUpClient(): Member
    {
        update_option('timezone', 'Africa/Kampala');
        $this->withoutMiddleware([\App\Http\Middleware\EnsureTwoFactorVerified::class, \App\Http\Middleware\EnforceAppVersion::class]);
        $this->admin = User::where('user_type', 'superadmin')->firstOrFail();
        $this->actingAs($this->admin);

        $this->product = LoanProduct::forceCreate([
            'name' => 'Schedule Test ' . uniqid(), 'minimum_amount' => 1000, 'maximum_amount' => 100000000,
            'late_payment_penalties' => 2.8, 'interest_rate' => 60, 'interest_type' => 'flat_rate',
            'term' => 6, 'term_period' => '+1 month', 'requires_savings_reserve' => 1, 'status' => 1,
        ]);
        $member = Member::forceCreate([
            'first_name' => 'Schedule', 'last_name' => 'Tester ' . uniqid(), 'member_no' => 'ST' . rand(10000, 99999),
            'country_code' => '256', 'mobile' => '0772' . rand(100000, 999999), 'branch_id' => DB::table('branches')->value('id'), 'status' => 1,
        ]);
        $currency = DB::table('currency')->where('base_currency', 1)->value('id') ?? DB::table('currency')->value('id');
        $sp       = DB::table('savings_products')->insertGetId(['name' => 'ST', 'currency_id' => $currency, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->account = DB::table('savings_accounts')->insertGetId([
            'account_number' => 'ST' . uniqid(), 'member_id' => $member->id, 'savings_product_id' => $sp,
            'status' => 1, 'opening_balance' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        \App\Services\AccountFeeService::record($member->id, max(1, \App\Services\AccountFeeService::amount()), 'cash', date('Y-m-d'));

        return $member;
    }

    private function pending(Member $member, string $firstPayment): Loan
    {
        $currency = DB::table('currency')->where('base_currency', 1)->value('id') ?? DB::table('currency')->value('id');

        return Loan::forceCreate([
            'loan_id' => 'ST' . rand(100000, 999999), 'loan_product_id' => $this->product->id, 'borrower_id' => $member->id,
            'currency_id' => $currency, 'applied_amount' => 1000000, 'late_payment_penalties' => 2.8,
            'first_payment_date' => $firstPayment, 'release_date' => Carbon::parse($firstPayment)->subMonth()->toDateString(),
            'debit_account_id' => $this->account, 'status' => 0, 'created_user_id' => $this->admin->id,
        ]);
    }

    /** Approved through the real approval screen. */
    private function approved(Member $member, string $firstPayment): Loan
    {
        $loan = $this->pending($member, $firstPayment);
        $this->post(route('loans.approve', $loan->id), ['account_id' => 'cash'])->assertRedirect();

        return $loan->fresh();
    }

    /** First installment paid, second 50 days late with a part payment, third 20 days late, rest ahead. */
    private function runningLoan(): Loan
    {
        $loan  = $this->approved($this->setUpClient(), Carbon::today()->subDays(80)->toDateString());
        $first = LoanRepayment::withoutGlobalScopes()->where('loan_id', $loan->id)->orderBy('id')->get();
        foreach ($first as $i => $r) {
            $r->repayment_date = match ($i) {
                0       => Carbon::today()->subDays(80),
                1       => Carbon::today()->subDays(50),
                2       => Carbon::today()->subDays(20),
                default => Carbon::today()->addDays(10)->addMonthsNoOverflow($i - 3),
            };
            $r->save();
        }
        LoanRepaymentService::apply($loan->fresh(), (float) $first[0]->amount_to_pay, Carbon::today()->subDays(80)->toDateString());
        LoanRepaymentService::apply($loan->fresh(), 100000, Carbon::today()->subDays(40)->toDateString());

        return $loan->fresh();
    }

    public function test_schedule_lists_every_installment_and_agrees_with_what_is_owed(): void
    {
        $loan = $this->runningLoan();
        $d    = LoanScheduleService::data($loan);
        $rows = collect($d['rows']);

        $this->assertCount(6, $rows);
        $this->assertSame(['paid', 'overdue', 'overdue', 'upcoming', 'upcoming', 'upcoming'], $rows->pluck('state')->all());
        $this->assertSame([0, 50, 20, 0, 0, 0], $rows->pluck('days_late')->all());
        $this->assertEqualsWithDelta((float) $loan->total_payable, $d['totals']['amount'], 0.001);

        // Still to pay matches the payment screen's arrears, late fees included.
        $owed = LoanRepaymentService::arrears($loan, date('Y-m-d'));
        $this->assertEqualsWithDelta($owed['owed']['total'], $d['totals']['left'], 0.01);
        $this->assertEqualsWithDelta($owed['overdue']['total'], $d['overdue']['total'], 0.01);
        $this->assertSame(2, $d['overdue']['count']);
        $this->assertEqualsWithDelta($owed['owed']['penalty'], $d['late_fees'], 0.01);

        // Amount paid is what the client handed over, late fee included.
        $this->assertEqualsWithDelta(100000, $rows[1]['paid'], 0.01);
        $this->assertGreaterThan(0, $rows[1]['fee_paid']);
        $this->assertEqualsWithDelta((float) $loan->total_payable / 6 + 100000, $d['totals']['paid'], 1);

        // The 30% savings (300,000) pay the last installments, newest first.
        $this->assertEqualsWithDelta(300000, $d['savings'], 0.01);
        $this->assertEqualsWithDelta($rows[5]['left'], $rows[5]['savings'], 0.01);
        $this->assertEquals(0, $rows[3]['savings']);
        $this->assertSame($rows[3]['date'], $d['next']['date']);
    }

    public function test_print_page_is_black_and_white_and_has_print_pdf_and_share(): void
    {
        $loan = $this->runningLoan();

        $res  = $this->get(route('loans.schedule_print', $loan->id))->assertOk();
        $res->assertSee('PAYMENT SCHEDULE')->assertSee($loan->borrower->name)->assertSee($loan->loan_id)
            ->assertSee('OVERDUE')->assertSee('PAID')->assertSee('Not yet due')->assertSee('Every month')
            ->assertSee('Print')->assertSee('Download PDF')->assertSee('Share')->assertSee('Client signature')
            ->assertSee(route('loans.schedule_pdf', $loan->id), false)->assertSee(route('loans.show', $loan->id), false);

        // Only black, white and no colour names anywhere in the page.
        preg_match_all('/#[0-9a-fA-F]{3,6}\b/', $res->getContent(), $m);
        $this->assertEmpty(array_diff(array_map('strtolower', $m[0]), ['#000', '#fff', '#000000', '#ffffff']), 'Colours found: ' . implode(', ', $m[0]));
        $this->assertDoesNotMatchRegularExpression('/(?<![\w-])(red|green|blue|orange|rgb\()/i', preg_replace('/<script.*?<\/script>/s', '', $res->getContent()));
    }

    public function test_schedule_downloads_as_pdf(): void
    {
        $loan = $this->runningLoan();

        $res = $this->get(route('loans.schedule_pdf', $loan->id))->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
        $this->assertStringContainsString('attachment; filename="Laven-Schedule-Schedule-Tester-', $res->headers->get('Content-Disposition'));
    }

    public function test_pending_loan_prints_the_proposed_schedule(): void
    {
        $loan = $this->pending($this->setUpClient(), Carbon::today()->addMonth()->toDateString());
        $d    = LoanScheduleService::data($loan);

        $this->assertTrue($d['proposed']);
        $this->assertCount(6, $d['rows']);
        $this->assertEqualsWithDelta($loan->calculateSchedule()['payable'], $d['totals']['amount'], 0.05);
        $this->assertEqualsWithDelta(0, $d['totals']['paid'], 0.001);

        $this->get(route('loans.schedule_print', $loan->id))->assertOk()
            ->assertSee('PROPOSED SCHEDULE')->assertDontSee('Not yet due')->assertDontSee('Still to pay</th>', false);
        $this->get(route('loans.show', $loan->id))->assertOk()->assertSee(route('loans.schedule_print', $loan->id), false);
    }

    public function test_fully_paid_loan_says_so(): void
    {
        $loan = $this->approved($this->setUpClient(), Carbon::today()->subMonths(7)->toDateString());
        foreach (LoanRepayment::withoutGlobalScopes()->where('loan_id', $loan->id)->orderBy('id')->get() as $r) {
            LoanRepaymentService::apply($loan->fresh(), (float) $r->amount_to_pay, $r->getRawOriginal('repayment_date'));
        }
        $loan = $loan->fresh();
        $this->assertSame(2, (int) $loan->status);

        $d = LoanScheduleService::data($loan);
        $this->assertSame(['paid'], array_values(array_unique(array_column($d['rows'], 'state'))));
        $this->assertEqualsWithDelta(0, $d['totals']['left'], 0.001);
        $this->get(route('loans.schedule_print', $loan->id))->assertOk()->assertSee('This loan is fully paid');
    }

    public function test_rescheduled_loan_shows_only_the_new_plan(): void
    {
        $loan = $this->runningLoan();
        $owed = LoanRepaymentService::arrears($loan, date('Y-m-d'))['owed']['total'];
        DB::transaction(fn () => LoanRescheduleService::apply($loan, Carbon::today()->addDays(5)->toDateString(), 4, $owed, 'test'));
        $loan = $loan->fresh();

        $d    = LoanScheduleService::data($loan);
        $rows = collect($d['rows']);
        // The paid first installment plus the 4 new ones; the replaced ones are left out.
        $this->assertCount(5, $rows);
        $this->assertSame('paid', $rows[0]['state']);
        $this->assertNotNull($d['rescheduled_on']);
        // Kept late fees are part of what is due on each new date.
        $this->assertGreaterThan(0, $d['carried']);
        $this->assertEqualsWithDelta(LoanRepaymentService::arrears($loan, date('Y-m-d'))['owed']['total'], $d['totals']['left'], 0.01);
        $this->assertEqualsWithDelta($rows->slice(1)->sum('amount'), $d['totals']['left'], 0.05);

        $this->get(route('loans.schedule_print', $loan->id))->assertOk()
            ->assertSee('This loan was rescheduled on')->assertSee('incl. earlier late fee');
    }

    public function test_only_staff_who_can_view_loans_or_members_can_print_it(): void
    {
        $loan  = $this->runningLoan();
        $staff = $this->admin->replicate(['email']);
        $staff->user_type = 'user';
        $staff->email = 'sched-' . uniqid() . '@example.com';
        $staff->role_id = \App\Models\Role::forceCreate(['name' => 'Sched ' . uniqid(), 'description' => 'test'])->id;
        $staff->all_branch_access = 1;
        $staff->save();

        $this->actingAs($staff)->get(route('loans.schedule_print', $loan->id))->assertForbidden();
        $this->actingAs($staff)->get(route('loans.schedule_pdf', $loan->id))->assertForbidden();

        \App\Models\AccessControl::forceCreate(['role_id' => $staff->role_id, 'permission' => 'loans.show']);
        $this->actingAs($staff->fresh())->get(route('loans.schedule_print', $loan->id))->assertOk();

        // Cancelled loans have no schedule.
        $loan->status = 3;
        $loan->save();
        $this->actingAs($this->admin)->get(route('loans.schedule_print', $loan->id))->assertNotFound();
    }

    /** A portal login for the loan's client. */
    private function clientLogin(Loan $loan): User
    {
        $user = User::forceCreate([
            'name' => $loan->borrower->name, 'email' => 'client-' . uniqid() . '@example.com',
            'password' => bcrypt('Secret123!'), 'user_type' => 'customer', 'status' => 1,
        ]);
        $member = $loan->borrower;
        $member->user_id = $user->id;
        $member->save();

        return $user->fresh();
    }

    public function test_client_prints_their_own_schedule_from_the_portal(): void
    {
        $loan   = $this->runningLoan();
        $client = $this->clientLogin($loan);

        $this->actingAs($client)->get(route('loans.my_schedule', $loan->id))->assertOk()
            ->assertSee('PAYMENT SCHEDULE')->assertSee($loan->loan_id)->assertSee('OVERDUE')
            ->assertSee(route('loans.my_schedule_pdf', $loan->id), false)
            ->assertSee(route('loans.loan_details', $loan->id), false)
            ->assertDontSee(route('loans.show', $loan->id), false);

        $pdf = $this->actingAs($client)->get(route('loans.my_schedule_pdf', $loan->id))->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // Reachable from My Loans and the loan's page.
        $this->actingAs($client)->get(route('loans.my_loans'))->assertOk()->assertSee(route('loans.my_schedule', $loan->id), false);
        $this->actingAs($client)->get(route('loans.loan_details', $loan->id))->assertOk()->assertSee(route('loans.my_schedule', $loan->id), false);

        // The staff URL is not for clients.
        $this->actingAs($client)->get(route('loans.schedule_print', $loan->id))->assertForbidden();
    }

    public function test_client_cannot_open_someone_elses_schedule(): void
    {
        $mine   = $this->runningLoan();
        $client = $this->clientLogin($mine);
        $other  = $this->pending($this->setUpClient(), Carbon::today()->addMonth()->toDateString());

        $this->actingAs($client)->get(route('loans.my_schedule', $other->id))->assertNotFound();
        $this->actingAs($client)->get(route('loans.my_schedule_pdf', $other->id))->assertNotFound();

        // Nor a cancelled loan of their own.
        $mine->status = 3;
        $mine->save();
        $this->actingAs($client)->get(route('loans.my_schedule', $mine->id))->assertNotFound();
    }
}
