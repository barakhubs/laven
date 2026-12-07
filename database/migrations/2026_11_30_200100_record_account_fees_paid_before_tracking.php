<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Account creation fees collected on 18 Nov 2026, before the system tracked
 * them (from the office's "people that have paid for account fees" sheet).
 * Matched on member number + name; anyone not found is skipped. For
 * "deducted" the fee was withheld from that loan's cash payout on top of
 * the application + processing fees, so it's recorded on the loan too.
 */
return new class extends Migration
{
    private array $paid = [
        // member_no, name, method, loan withheld from
        ['20261154', 'FAIDA NADIA',      'deducted', 'BSN620261033'],
        ['20261013', 'MESIKU ROSEMARY',  'deducted', 'BSN420261029'],
        ['20261022', 'EMVIKIA JULIET',   'deducted', 'BSN820261011'],
        ['20261155', 'BAKO NEZIMA',      'deducted', 'BSN520261016'],
        ['20261052', 'ANDICIA VICKY',    'cash',     null],
        ['20261150', 'DRATERU GLORIA',   'deducted', 'BSN520261017'],
        ['20261105', 'MANDERA ESABELLA', 'deducted', 'BSN620261034'],
        ['20261095', 'DRABARU MOLLY',    'cash',     null],
        ['20261070', 'KALIRU FOSCA',     'cash',     null],
    ];

    public function up(): void
    {
        $now = now();
        foreach ($this->paid as [$memberNo, $name, $method, $loanCode]) {
            $member = DB::table('members')->where('member_no', $memberNo)->first();
            if (! $member || strtoupper(trim($member->first_name . ' ' . $member->last_name)) !== $name) {
                continue;
            }
            if (DB::table('account_fees')->where('member_id', $member->id)->exists()) {
                continue;
            }

            $loanId = null;
            if ($loanCode) {
                $loanId = DB::table('loans')->where('loan_id', $loanCode)->where('borrower_id', $member->id)->value('id');
                if (! $loanId) {
                    continue;
                }
                DB::table('loans')->where('id', $loanId)->update(['account_fee' => 10000]);
            }

            DB::table('account_fees')->insert([
                'member_id'  => $member->id,
                'amount'     => 10000,
                'paid_on'    => '2026-11-18',
                'method'     => $method,
                'loan_id'    => $loanId,
                'note'       => 'Recorded from the paper list (paid before the system tracked account fees)',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        foreach ($this->paid as [$memberNo, , , $loanCode]) {
            $memberId = DB::table('members')->where('member_no', $memberNo)->value('id');
            if ($memberId) {
                DB::table('account_fees')->where('member_id', $memberId)->where('paid_on', '2026-11-18')->delete();
            }
            if ($loanCode) {
                DB::table('loans')->where('loan_id', $loanCode)->update(['account_fee' => 0]);
            }
        }
    }
};
