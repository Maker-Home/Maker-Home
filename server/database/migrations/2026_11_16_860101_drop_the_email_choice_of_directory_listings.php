<?php

/*
 * The member directory shows no email address (docs/design.md DIR-1, D298), so a person no longer
 * chooses whether theirs shows. The column held that choice and nothing reads it now.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the column.
     */
    public function up(): void
    {
        Schema::table('directory_listings', static function (Blueprint $table): void {
            $table->dropColumn('show_email');
        });
    }
};
