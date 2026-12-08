<?php

/*
 * A class review's pictures (docs/design.md EVT-47): pictures the person took at the class, at most five for a
 * review, each a record under it with its width and height as its header gave them, and the moment an admin
 * approved it for the course's page, null until then. Who added and who approved is the audit trail's. A
 * record, audited, with a public id; no column has a default and no foreign key acts by itself (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('class_review_pictures', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('class_review_id')->constrained('class_reviews');
            $table->integer('width');
            $table->integer('height');
            $table->timestampTz('approved_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->index(['class_review_id', 'approved_at']);
        });
        DB::statement('ALTER TABLE class_review_pictures ADD CONSTRAINT class_review_pictures_size_above_nothing CHECK (width > 0 AND height > 0)');
    }
};
