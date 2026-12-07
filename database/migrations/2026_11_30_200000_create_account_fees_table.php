<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account creation fee: paid once per member before their first loan from
 * now on, in cash or withheld from a loan payout. One row per member.
 * loans.account_fee is what was withheld from that loan's payout for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_fees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('member_id')->unique();
            $table->decimal('amount', 15, 2);
            $table->date('paid_on');
            $table->string('method', 20); // cash | deducted
            $table->unsignedBigInteger('loan_id')->nullable();
            $table->string('note')->nullable();
            $table->unsignedBigInteger('created_user_id')->nullable();
            $table->timestamps();

            $table->index('paid_on');
        });

        Schema::table('loans', function (Blueprint $table) {
            $table->decimal('account_fee', 15, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('loans', function (Blueprint $table) {
            $table->dropColumn('account_fee');
        });
        Schema::dropIfExists('account_fees');
    }
};
