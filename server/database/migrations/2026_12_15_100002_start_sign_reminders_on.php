<?php

/*
 * The reminders of what is still to sign, the organization's setting `sessionSignRemindersEnabled`, start on
 * (docs/design.md AGR-5). A setting with no row already answers its new default. A row that still holds the
 * old default, false, is set to true, as though it had never been set; a row set to anything else is left.
 * It prints how many rows it changed. It names the setting as a plain string and uses no class of the code.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\ConsoleOutput;

return new class extends Migration
{
    /**
     * Set a row that holds the old default to the new one.
     */
    public function up(): void
    {
        $reminders = DB::update("UPDATE settings SET value = 'true', updated_at = now() WHERE name = 'sessionSignRemindersEnabled' AND value = 'false'");

        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            (new ConsoleOutput)->writeln("  Sign reminders set on from the old default: {$reminders}.");
        }
    }
};
