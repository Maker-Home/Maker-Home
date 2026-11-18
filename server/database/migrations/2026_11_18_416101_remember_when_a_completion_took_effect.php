<?php

/*
 * The moment a registration's completion first took effect (docs/design.md EVT-10, CERT-3): when its class's
 * attendance was submitted with it marked, or when an admin who manages events marked it after. It is a
 * fact of the past and cannot be worked out again once a mark is cleared and set, so `registration.completed`
 * is announced once for a registration however often its mark changes. Null for one whose completion never
 * took effect.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add when a registration's completion first took effect.
     */
    public function up(): void
    {
        Schema::table('event_registrations', function (Blueprint $registrations): void {
            $registrations->timestampTz('completion_took_effect_at', 6)->nullable();
        });
    }
};
