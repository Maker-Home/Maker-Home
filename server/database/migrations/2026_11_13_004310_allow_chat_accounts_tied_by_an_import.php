<?php

/*
 * A chat account can be tied to a person by an import, beside by hand and by a match (docs/design.md
 * SLK-2, MIG-2, D193): the account id the other system keeps on a person's record. The rule of the
 * column's values gains the third.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Widen the rule of how an account was tied.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE chat_accounts DROP CONSTRAINT chat_accounts_tied_by_known');
        DB::statement("ALTER TABLE chat_accounts ADD CONSTRAINT chat_accounts_tied_by_known CHECK (tied_by IN ('match', 'hand', 'import'))");
    }
};
