<?php

/*
 * Which ended holdings of a role were announced (`docs/reference/pluginsAndHooks.md`, PRM-6, D154): one row a
 * holding whose `role.ended` was announced, written in the transaction that announced it, so an end made
 * by a change, and one reached by its date that the daily job finds, is each announced once. It is a
 * working table, a claim written outside the audit path; the end itself is on the holding's record.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('role_end_announcements', function (Blueprint $table): void {
            $table->foreignId('role_grant_id')->primary()->constrained('role_grants');
        });
    }
};
