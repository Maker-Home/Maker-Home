<?php

/*
 * The accounting export (docs/design.md PAY-15, QBO-3, QBO-4, QBO-10, PAY-76).
 *
 * `accounting_postings`, working state as the payment companies' own transactions are: one row for each
 * record of money tried at the accounting plugin, by the record's type and this system's reference for it,
 * with where it stands, its tries, its last fault in the books' words, what the books made of it (their type,
 * id, address and short key), the request id each try carries, the person it is of and the payment plugin
 * the money went through, for the lists' filters. What waits with no row is worked out from the records.
 *
 * `accounting_payees`, working state: the books' id for a person, as a customer or a vendor, at one company of
 * the books (`company`, the books' own id of it), which a posting made or found, or the treasurer picked, kept so
 * no posting makes a second. An id of one company is never used at another, and one id of a company is one
 * person's.
 *
 * A reimbursement request's approval names the expense account of its receipt in the books, by the books' id
 * and name (PAY-76); null where no accounting plugin is on.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables and add the two columns.
     */
    public function up(): void
    {
        Schema::create('accounting_postings', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->text('record_type');
            $table->text('record_id');
            $table->text('day');
            $table->text('currency');
            $table->bigInteger('amount');
            $table->foreignId('person_id')->nullable()->constrained('people');
            $table->text('payment_plugin')->nullable();
            $table->text('state');
            $table->integer('tries');
            $table->timestampTz('next_try_at', 6)->nullable();
            $table->text('last_fault_code')->nullable();
            $table->text('last_fault_words')->nullable();
            $table->text('external_type')->nullable();
            $table->text('external_id')->nullable();
            $table->text('external_link')->nullable();
            $table->text('doc_number')->nullable();
            $table->text('request_id');
            $table->timestampTz('posted_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'record_type', 'record_id']);
            $table->index(['state', 'next_try_at']);
            $table->index(['person_id', 'id']);
            $table->index(['record_type', 'record_id']);
        });

        Schema::create('accounting_payees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plugin_id')->constrained('plugins');
            $table->foreignId('person_id')->constrained('people');
            $table->text('company');
            $table->text('type');
            $table->text('reference');
            $table->text('name');
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'person_id', 'company', 'type']);
            $table->unique(['plugin_id', 'company', 'type', 'reference']);
        });

        Schema::table('reimbursement_requests', function (Blueprint $table): void {
            $table->text('expense_account_reference')->nullable();
            $table->text('expense_account_name')->nullable();
        });
    }
};
