<?php

/*
 * The chat accounts an admin untied from a person by hand (docs/design.md SLK-2, R206): a record of the
 * notifications part, so that the match by email never ties that account to that person again, by the
 * daily run or by a new sign-in address. A tie of the account to the person by hand clears it. One row
 * for each person, transport and account. Nothing was recorded before, so no row is filled.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('untied_chat_accounts', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('provider_id')->constrained('providers');
            $table->text('account');
            $table->timestampsTz(6);

            $table->unique(['person_id', 'provider_id', 'account']);
            $table->index('provider_id');
        });
        DB::statement("ALTER TABLE untied_chat_accounts ADD CONSTRAINT untied_chat_accounts_has_account CHECK (account <> '')");
    }
};
