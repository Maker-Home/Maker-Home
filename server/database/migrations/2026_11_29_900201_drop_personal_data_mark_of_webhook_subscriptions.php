<?php

/*
 * An outgoing webhook subscription is no longer marked as carrying personal data (docs/design.md INT-8):
 * every outside subscription is sent a hook's ids and the names of the fields that changed, and never a
 * fact of it, so the column that held the mark goes.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Drop the column.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE webhook_subscriptions DROP COLUMN carries_personal_data');
    }
};
