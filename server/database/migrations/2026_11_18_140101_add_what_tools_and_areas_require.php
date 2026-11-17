<?php

/*
 * What tools and areas require (docs/design.md CERT-2, ACC-2): the certifications attached to a tool
 * (`tool_certifications`) and to an area (`area_certifications`), ten at most on each, each named once.
 * A tool asks for every one it lists. An area's row says whether the area marks it as required: then
 * nobody enters the area, or uses anything inside it, without it. Who may come into an area is worked out
 * from these rows at each check, and no column holds it (P6).
 *
 * Like every record table, neither has a default but its key and public id, and their references act on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the two tables.
     */
    public function up(): void
    {
        Schema::create('tool_certifications', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('tool_id')->constrained('tools');
            $table->foreignId('certification_id')->constrained('certifications');
            $table->timestampsTz(6);

            $table->unique(['tool_id', 'certification_id']);
            $table->index('certification_id');
        });

        Schema::create('area_certifications', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('area_id')->constrained('areas');
            $table->foreignId('certification_id')->constrained('certifications');
            $table->boolean('required');
            $table->timestampsTz(6);

            $table->unique(['area_id', 'certification_id']);
            $table->index('certification_id');
        });
    }
};
