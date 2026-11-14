<?php

/*
 * The integration keys part (docs/design.md SEC-28, PRM-12, D154): the alert on a volume far from a key's
 * norm is raised once for a key and a day, and the claim that makes it once is kept beside the key's
 * other working stamps.
 *
 * key_activity gains volume_alerted_on, the latest UTC day for which the key's volume was counted as a
 * security event: a run that finds the day already claimed raises nothing, so two runs, or a run repeated,
 * raise it once. It is working state, as the rest of the row is, and null until the first alert.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        Schema::table('key_activity', function (Blueprint $table): void {
            $table->date('volume_alerted_on')->nullable();
        });
    }
};
