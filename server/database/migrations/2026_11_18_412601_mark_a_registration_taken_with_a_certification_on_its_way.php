<?php

/*
 * A registration taken with a certification on its way (docs/design.md CERT-5, QUE-3): whether, when it
 * was confirmed, a certification its class's course requires was not held by its person and was on its
 * way by a seat in an earlier class, set once as it is confirmed. It tells a registration that rested on
 * an earlier class from one an admin made past the requirement, which the queue of certifications not
 * earned leaves out. Null until it is confirmed. Like every column of a record table, it has no default.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the mark.
     */
    public function up(): void
    {
        Schema::table('event_registrations', function (Blueprint $registrations): void {
            $registrations->boolean('certification_on_its_way')->nullable();
        });
    }
};
