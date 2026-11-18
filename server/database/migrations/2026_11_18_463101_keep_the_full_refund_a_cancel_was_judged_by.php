<?php

/*
 * The moment a registration's full refund ran to when it was canceled (docs/design.md EVT-7, EVT-8), written
 * once by the cancel beside when it was canceled and never changed afterwards: an event keeps only its last
 * move and its meetings as they now stand, so the terms a cancel was judged by cannot be worked out again
 * once the event moves. A registration canceled before this has nothing written, and is judged as before.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the column, empty on every registration there already is, and written only on one canceled.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE event_registrations ADD COLUMN full_refund_until timestamp(6) with time zone NULL');
        DB::statement('ALTER TABLE event_registrations ADD CONSTRAINT event_registrations_full_refund_until_canceled CHECK (full_refund_until IS NULL OR canceled_at IS NOT NULL)');
    }
};
