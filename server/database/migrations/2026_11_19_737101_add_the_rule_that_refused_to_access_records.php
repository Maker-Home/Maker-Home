<?php

/*
 * The record of an access check keeps the plugin's rule that refused it first (docs/design.md ACC-2 step 8,
 * ACC-13, INT-10): the plugin's name, and the rule's own reason code, none where the rule failed. Both are
 * empty for a check no rule refused, and a code is kept only with its plugin, of a check that refused.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the two facts.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE access_records ADD COLUMN rule_plugin text, ADD COLUMN rule_code text');
        DB::statement('ALTER TABLE access_records ADD CONSTRAINT access_records_rule_refused CHECK ((rule_plugin IS NULL OR NOT allowed) AND (rule_code IS NULL OR rule_plugin IS NOT NULL))');
    }
};
