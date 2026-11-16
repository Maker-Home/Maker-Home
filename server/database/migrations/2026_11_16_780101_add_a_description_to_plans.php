<?php

/*
 * A plan's description (docs/design.md MEM-3): what the plan is and who it is for, in plain text, which the
 * join pages show beside its price. Null for a plan that has none, as every plan made before has.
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
        Schema::table('plans', function (Blueprint $table): void {
            $table->text('description')->nullable();
        });
    }
};
