<?php

/*
 * A piece's screen may be a web page, and a piece reports what it shows (docs/design.md HW-9, HW-14, HW-15).
 *
 * hardware.screen_url is the web page address a piece of a type that states its layouts is told to show, in
 * place of a layout: null for none, and never beside a layout. hardware_health.showing_url and
 * hardware_health.showing_since are what the piece said it shows in its last report and since when, both null
 * where it said nothing. No row is converted: no piece shows a web page, and no report said what it showed.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the three columns.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE hardware ADD COLUMN screen_url text');
        DB::statement('ALTER TABLE hardware ADD CONSTRAINT hardware_screen_url_alone CHECK (screen_url IS NULL OR screen_layout IS NULL)');
        DB::statement('ALTER TABLE hardware_health ADD COLUMN showing_url text');
        DB::statement('ALTER TABLE hardware_health ADD COLUMN showing_since timestamptz(6)');
        DB::statement('ALTER TABLE hardware_health ADD CONSTRAINT hardware_health_showing_whole CHECK ((showing_url IS NULL) = (showing_since IS NULL))');
    }
};
