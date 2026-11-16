<?php

/*
 * Who canceled a membership (docs/design.md MEM-9): the person who pressed cancel, the payer or an admin acting
 * for them, written beside the moment it was canceled and cleared with it when the cancellation is taken back.
 * Null for a membership nobody canceled.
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
            $table->foreignId('canceled_by_person_id')->nullable()->constrained('people');
        });
    }
};
