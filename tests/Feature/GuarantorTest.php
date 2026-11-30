<?php
namespace Tests\Feature;

use App\Models\Guarantor;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GuarantorTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private int $loanId;
    private int $borrowerId;
    private int $memberId;
    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();
        update_option('timezone', 'Africa/Kampala');
        $this->withoutMiddleware([\App\Http\Middleware\EnsureTwoFactorVerified::class, \App\Http\Middleware\EnforceAppVersion::class]);
        $this->admin = User::where('user_type', 'superadmin')->firstOrFail();

        $now        = now();
        $currencyId = DB::table('currency')->insertGetId(['name' => 'UGT', 'exchange_rate' => 1, 'base_currency' => 0, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->borrowerId = DB::table('members')->insertGetId(['first_name' => 'Test', 'last_name' => 'Borrower', 'member_no' => 'GT-B1', 'nin' => 'CM00000000BORR', 'created_at' => $now, 'updated_at' => $now]);
        $this->memberId   = DB::table('members')->insertGetId(['first_name' => 'Saver', 'last_name' => 'Member', 'member_no' => 'GT-M1', 'nin' => 'CM00000000SAVE', 'created_at' => $now, 'updated_at' => $now]);

        $productId = DB::table('loan_products')->insertGetId(['name' => 'GT Product', 'minimum_amount' => 1, 'maximum_amount' => 99999999, 'late_payment_penalties' => 0, 'interest_rate' => 2.8, 'interest_type' => 'fixed_rate', 'term' => 3, 'term_period' => '+1 month', 'created_at' => $now, 'updated_at' => $now]);
        $this->loanId = DB::table('loans')->insertGetId(['loan_id' => 'GT-LOAN-1', 'loan_product_id' => $productId, 'borrower_id' => $this->borrowerId, 'first_payment_date' => $now->copy()->addMonth()->toDateString(), 'currency_id' => $currencyId, 'applied_amount' => 1000000, 'late_payment_penalties' => 0, 'status' => 0, 'created_at' => $now, 'updated_at' => $now]);

        $savingsProductId = DB::table('savings_products')->insertGetId(['name' => 'GT Savings', 'currency_id' => $currencyId, 'status' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $this->accountId  = DB::table('savings_accounts')->insertGetId(['account_number' => 'GT-SAV-1', 'member_id' => $this->memberId, 'savings_product_id' => $savingsProductId, 'status' => 1, 'opening_balance' => 0, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('transactions')->insert(['member_id' => $this->memberId, 'savings_account_id' => $this->accountId, 'trans_date' => $now, 'amount' => 800000, 'dr_cr' => 'cr', 'type' => 'Deposit', 'method' => 'Manual', 'status' => 2, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function external(array $overrides = []): array
    {
        return array_merge([
            'loan_id' => $this->loanId, 'guarantor_type' => 'external', 'name' => 'Okello Peter',
            'country_code' => '256', 'phone' => '0772 123456', 'nin' => 'cm91234567abcd',
            'address' => 'Kireka, Kira Municipality, Wakiso', 'relationship' => 'Brother',
            'occupation' => 'Teacher', 'amount' => 500000,
        ], $overrides);
    }

    public function test_outside_guarantor_is_saved_without_a_member_or_savings_account(): void
    {
        $res = $this->actingAs($this->admin)->post('/admin/guarantors', $this->external(), ['X-Requested-With' => 'XMLHttpRequest']);
        $res->assertOk()->assertJson(['result' => 'success']);

        $g = Guarantor::where('loan_id', $this->loanId)->sole();
        $this->assertTrue($g->isExternal());
        $this->assertNull($g->member_id);
        $this->assertNull($g->savings_account_id);
        $this->assertSame('+256772123456', $g->phone);
        $this->assertSame('CM91234567ABCD', $g->nin);
        $this->assertSame('Okello Peter', $g->display_name);

        // Shown on the loan page with the contact details.
        $this->actingAs($this->admin)->get("/admin/loans/{$this->loanId}")
            ->assertOk()->assertSee('Okello Peter')->assertSee('+256772123456')->assertSee('CM91234567ABCD')->assertSee('Kireka, Kira Municipality, Wakiso');
    }

    public function test_outside_guarantor_blocks_no_ones_savings(): void
    {
        $this->assertEquals(800000, get_account_balance($this->accountId, $this->memberId));
        $this->actingAs($this->admin)->post('/admin/guarantors', $this->external(), ['X-Requested-With' => 'XMLHttpRequest'])->assertJson(['result' => 'success']);

        $this->assertEquals(800000, get_account_balance($this->accountId, $this->memberId));
        $this->assertEquals(0, get_blocked_balance($this->accountId, $this->memberId));
    }

    public function test_outside_guarantor_needs_name_phone_valid_nin_and_address(): void
    {
        $res = $this->actingAs($this->admin)->post('/admin/guarantors', $this->external(['name' => '', 'phone' => '', 'nin' => 'SHORT', 'address' => '']), ['X-Requested-With' => 'XMLHttpRequest']);
        $res->assertJson(['result' => 'error']);
        $this->assertCount(4, $res->json('message'));
        $this->assertSame(0, Guarantor::where('loan_id', $this->loanId)->count());
    }

    public function test_borrower_cannot_be_their_own_outside_guarantor(): void
    {
        $res = $this->actingAs($this->admin)->post('/admin/guarantors', $this->external(['nin' => 'CM00000000BORR']), ['X-Requested-With' => 'XMLHttpRequest']);
        $res->assertJson(['result' => 'error']);
        $this->assertSame(0, Guarantor::where('loan_id', $this->loanId)->count());
    }

    public function test_id_copy_upload_and_switching_to_member_guarantor(): void
    {
        $this->actingAs($this->admin)->post('/admin/guarantors', $this->external(['id_document' => UploadedFile::fake()->image('id.jpg')]), ['X-Requested-With' => 'XMLHttpRequest'])->assertJson(['result' => 'success']);
        $g = Guarantor::where('loan_id', $this->loanId)->sole();
        $this->assertNotNull($g->id_document);
        $file = public_path('uploads/media/' . $g->id_document);
        $this->assertFileExists($file);

        // Edit: turn it into a member guarantor; outside details and the ID copy are cleared.
        $this->actingAs($this->admin)->post("/admin/guarantors/{$g->id}", [
            '_method' => 'PATCH', 'loan_id' => $this->loanId, 'guarantor_type' => 'member',
            'member_id' => $this->memberId, 'savings_account_id' => $this->accountId, 'amount' => 300000,
        ], ['X-Requested-With' => 'XMLHttpRequest'])->assertJson(['result' => 'success']);

        $g->refresh();
        $this->assertFalse($g->isExternal());
        $this->assertNull($g->nin);
        $this->assertNull($g->id_document);
        $this->assertFileDoesNotExist($file);
        $this->assertEquals(500000, get_account_balance($this->accountId, $this->memberId));
    }

    public function test_member_guarantor_still_blocks_savings_and_checks_balance(): void
    {
        $member = ['loan_id' => $this->loanId, 'guarantor_type' => 'member', 'member_id' => $this->memberId, 'savings_account_id' => $this->accountId];

        $this->actingAs($this->admin)->post('/admin/guarantors', $member + ['amount' => 900000], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertJson(['result' => 'error', 'message' => ['Insufficient account balance']]);

        $this->actingAs($this->admin)->post('/admin/guarantors', $member + ['amount' => 600000], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertJson(['result' => 'success']);
        $this->assertEquals(200000, get_account_balance($this->accountId, $this->memberId));

        // The borrower can't guarantee their own loan.
        $this->actingAs($this->admin)->post('/admin/guarantors', ['member_id' => $this->borrowerId] + $member + ['amount' => 1], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertJson(['result' => 'error']);
    }

    public function test_a_guarantee_on_another_members_pending_loan_does_not_block_this_account(): void
    {
        $otherId = DB::table('members')->insertGetId(['first_name' => 'Other', 'last_name' => 'Saver', 'member_no' => 'GT-M2', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('guarantors')->insert(['loan_id' => $this->loanId, 'guarantor_type' => 'member', 'member_id' => $otherId, 'savings_account_id' => 999999, 'amount' => 250000, 'created_at' => now(), 'updated_at' => now()]);

        // Before the fix the unbracketed "status = 0 OR status = 1" subtracted this from every account.
        $this->assertEquals(800000, get_account_balance($this->accountId, $this->memberId));
    }
}
