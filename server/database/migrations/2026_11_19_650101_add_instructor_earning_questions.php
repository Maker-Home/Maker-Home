<?php

/*
 * An instructor's question on a line of what they earned (docs/design.md INS-7, API-22, P7):
 * `instructor_earning_questions`, one question on one line, its note, who asked it, and once the treasurer
 * answers it the answer, when, and who answered, a person or an integration key, exactly one of the two.
 * A question is written once and changed once, when it is answered; nothing of it is ever removed. A line
 * has at most one question without an answer, held by a partial unique index; once it is answered, the
 * line may be questioned again. A merge of two people moves a column that names the person merged and
 * changes nothing else. No column has a default and no foreign key acts (R51).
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
        $questions = 'instructor_earning_questions';
        Schema::create($questions, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->text('public_id')->unique();
            $blueprint->foreignId('instructor_earning_id')->constrained('instructor_earnings');
            $blueprint->text('note');
            $blueprint->foreignId('asked_by_person_id')->constrained('people');
            $blueprint->text('answer')->nullable();
            $blueprint->foreignId('answered_by_person_id')->nullable()->constrained('people');
            $blueprint->foreignId('answered_by_integration_key_id')->nullable()->constrained('integration_keys');
            $blueprint->timestampTz('answered_at', 6)->nullable();
            $blueprint->timestampsTz(6);

            $blueprint->index('instructor_earning_id');
            $blueprint->index('asked_by_person_id');
            $blueprint->index('answered_by_person_id');
            $blueprint->index('answered_by_integration_key_id');
        });
        DB::statement("CREATE UNIQUE INDEX {$questions}_one_open ON {$questions} (instructor_earning_id) WHERE answered_at IS NULL");
        // A question without an answer names nobody who answered it; one answered has its answer and names
        // exactly one of a person and a key.
        DB::statement("ALTER TABLE {$questions} ADD CONSTRAINT {$questions}_one_answered_by CHECK ("
            .'(answered_at IS NULL AND answer IS NULL AND answered_by_person_id IS NULL AND answered_by_integration_key_id IS NULL)'
            .' OR (answered_at IS NOT NULL AND answer IS NOT NULL AND (answered_by_person_id IS NULL) <> (answered_by_integration_key_id IS NULL)))');
    }
};
