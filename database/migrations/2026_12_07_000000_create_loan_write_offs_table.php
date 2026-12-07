<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loan write-offs (LoanWriteOffService). Writing a loan off stops counting
 * it as an asset; the client still owes it.
 *
 *  - loan_write_offs: one row per write-off, with the reason, who did it,
 *    what the loan owed that day, what the 30% reserve paid first and what
 *    was written off. A reversed write-off keeps its row (reversed_at).
 *  - loan_payments.write_off_id: set on payments taken after the write-off
 *    (recoveries), so what was recovered is the sum of those payments.
 */
class CreateLoanWriteOffsTable extends Migration
{
    public function up()
    {
        if (! Schema::hasTable('loan_write_offs')) {
            Schema::create('loan_write_offs', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('loan_id');
                $table->date('written_off_on');
                $table->text('reason');
                // Owed on the day, before the reserve.
                $table->decimal('owed_principal', 15, 2)->default(0);
                $table->decimal('owed_interest', 15, 2)->default(0);
                $table->decimal('owed_penalty', 15, 2)->default(0);
                // Taken from the 30% reserve first, and its payment.
                $table->decimal('reserve_applied', 15, 2)->default(0);
                $table->unsignedBigInteger('reserve_payment_id')->nullable();
                // Written off: what was still owed after the reserve.
                $table->decimal('principal', 15, 2)->default(0);
                $table->decimal('interest', 15, 2)->default(0);
                $table->decimal('penalty', 15, 2)->default(0);
                $table->decimal('amount', 15, 2)->default(0);
                // The penalty stop covering the open installments.
                $table->unsignedBigInteger('loan_penalty_pause_id')->nullable();
                $table->unsignedBigInteger('created_user_id')->nullable();
                $table->timestamp('reversed_at')->nullable();
                $table->unsignedBigInteger('reversed_by')->nullable();
                $table->text('reversal_reason')->nullable();
                $table->timestamps();

                $table->index('loan_id');
                $table->index('written_off_on');
            });
        }

        Schema::table('loan_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('loan_payments', 'write_off_id')) {
                $table->unsignedBigInteger('write_off_id')->nullable();
                $table->index('write_off_id');
            }
        });
    }

    public function down()
    {
        Schema::table('loan_payments', function (Blueprint $table) {
            $table->dropIndex(['write_off_id']);
            $table->dropColumn('write_off_id');
        });
        Schema::dropIfExists('loan_write_offs');
    }
}
