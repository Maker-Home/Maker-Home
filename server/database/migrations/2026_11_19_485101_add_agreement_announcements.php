<?php

/*
 * Which person was told to sign a new version of an agreement again by a day (docs/design.md AGR-3):
 * `agreement_announcements`, a working table, so the hourly job that tells each person asked, once when
 * the version is published and again 7 days before the day, tells each once however often it runs.
 *
 * A claim names the person, the agreement, the day and the moment. A later version that asks another
 * day has moments of its own. Who is current, and by when they must sign again, are never read from here
 * (P6). A merge moves a claim to the person kept, and drops one the kept person has already.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of claims.
     */
    public function up(): void
    {
        Schema::create('agreement_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('agreement_id')->constrained('agreements');
            $table->date('sign_again_by');
            $table->text('moment');
            $table->timestampTz('announced_at', 6);

            $table->unique(['person_id', 'agreement_id', 'sign_again_by', 'moment']);
        });
    }
};
