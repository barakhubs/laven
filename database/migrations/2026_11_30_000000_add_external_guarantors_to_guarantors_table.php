<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A guarantor no longer has to be a member: an outside guarantor is recorded
 * by name, phone, NIN and address, has no savings account, and nothing is
 * blocked for them (the savings-block queries match on savings_account_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guarantors', function (Blueprint $table) {
            $table->bigInteger('member_id')->unsigned()->nullable()->change();
            $table->bigInteger('savings_account_id')->unsigned()->nullable()->change();

            $table->string('guarantor_type', 20)->default('member')->after('loan_id');
            $table->string('name', 191)->nullable()->after('savings_account_id');
            $table->string('phone', 30)->nullable()->after('name');
            $table->string('nin', 20)->nullable()->after('phone');
            $table->text('address')->nullable()->after('nin');
            $table->string('relationship', 100)->nullable()->after('address');
            $table->string('occupation', 150)->nullable()->after('relationship');
            $table->string('id_document', 191)->nullable()->after('occupation');
        });
    }

    public function down(): void
    {
        Schema::table('guarantors', function (Blueprint $table) {
            $table->dropColumn(['guarantor_type', 'name', 'phone', 'nin', 'address', 'relationship', 'occupation', 'id_document']);
        });
        // member_id / savings_account_id stay nullable: outside guarantors may still hold nulls.
    }
};
