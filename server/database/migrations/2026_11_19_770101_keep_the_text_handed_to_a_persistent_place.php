<?php

/*
 * A write to a persistent place whose answer was lost is known even where the text has changed since
 * (docs/design.md MSG-12): a holding keeps the text it is about to hand to the message transport
 * (`pending_text`), saved before the call and cleared once what the transport answered is kept. A read that
 * answers it is the system's own write, not a person's change.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the column to the holdings.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE persistent_place_holdings ADD COLUMN pending_text text NULL');
    }
};
