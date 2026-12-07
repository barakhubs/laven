<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A repayment bigger than what the loan still owes clears the loan; the extra
 * is recorded here and, for cash, the deposit that put it on the client's
 * savings account (deleted with the payment).
 */
class AddOverpaymentToLoanPaymentsTable extends Migration
{
    public function up()
    {
        Schema::table('loan_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('loan_payments', 'overpayment')) {
                $table->decimal('overpayment', 10, 2)->default(0)->after('total_amount');
            }
            if (! Schema::hasColumn('loan_payments', 'overpayment_transaction_id')) {
                $table->unsignedBigInteger('overpayment_transaction_id')->nullable()->after('overpayment');
            }
        });
    }

    public function down()
    {
        Schema::table('loan_payments', function (Blueprint $table) {
            $table->dropColumn(['overpayment', 'overpayment_transaction_id']);
        });
    }
}
