<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Interest-only loans used to set the daily penalty on the final installment
 * (which carries the whole principal) from the monthly interest only. Bring
 * the not-yet-due final installments in line with the other products: the
 * rate on the principal in the installment. Installments already due are
 * left alone so nothing a client owes today changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $today = date('Y-m-d');

        $rows = DB::table('loan_repayments')
            ->join('loans', 'loans.id', '=', 'loan_repayments.loan_id')
            ->join('loan_products', 'loan_products.id', '=', 'loans.loan_product_id')
            ->where('loan_products.interest_type', 'interest_only')
            ->where('loan_repayments.status', 0)
            ->where('loan_repayments.principal_amount', '>', 0)
            ->where('loan_repayments.repayment_date', '>=', $today)
            ->get(['loan_repayments.id', 'loan_repayments.principal_amount', 'loans.late_payment_penalties']);

        foreach ($rows as $row) {
            DB::table('loan_repayments')->where('id', $row->id)->update([
                'penalty' => round(((float) $row->late_payment_penalties / 100) * (float) $row->principal_amount, 2),
            ]);
        }
    }

    public function down(): void
    {
        // Not reversible: the old figure was the rate on the monthly interest,
        // which can be recomputed from the installment if ever needed.
    }
};
