<?php

/*
 * A program's channel follows one directory, chosen on its directory sync (docs/design.md SLK-12): the people
 * who completed the program, or the holders of a certification it grants. A certification keeps nothing about
 * the channel, so `certifications.removes_from_program_channel` is dropped.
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
        Schema::table('certifications', function (Blueprint $table): void {
            $table->dropColumn('removes_from_program_channel');
        });
    }
};
