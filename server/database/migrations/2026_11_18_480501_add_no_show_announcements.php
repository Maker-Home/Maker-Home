<?php

/*
 * Which no-shows were announced (docs/design.md EVT-21): `no_show_announcements`, a working table, so the
 * job that settles a class's no-shows announces `noShow.recorded` once for a registration however often it
 * runs, a run tried again after it failed part way included. A claim names the registration and when it
 * was written. Whether a registration is a no-show, and its step, are never read from here (P6).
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
        Schema::create('no_show_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('event_registration_id')->unique()->constrained('event_registrations');
            $table->timestampTz('announced_at', 6);
        });
    }
};
