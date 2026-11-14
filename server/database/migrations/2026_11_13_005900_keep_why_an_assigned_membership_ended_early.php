<?php

/*
 * Why an admin ended an assigned membership early (docs/design.md MEM-11, SEC-10, AUD-9): the reason,
 * written beside the end day the admin moved, and for admins only. Who ended it, and when, are the audit
 * trail's. Null for a membership nobody ended early.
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
        Schema::table('memberships', function (Blueprint $table): void {
            $table->text('end_reason')->nullable();
        });
    }
};
