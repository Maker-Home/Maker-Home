<?php

/*
 * Each notification is on or off for the whole organization (docs/design.md NTF-1, MIG-42): one row for each
 * notification an admin turned, and none for one that is off.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of the switches.
     */
    public function up(): void
    {
        Schema::create('notification_switches', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('notification_key')->unique();
            $table->boolean('enabled');
            $table->timestampsTz(6);
        });
    }
};
