<?php

/*
 * The record of deferred migration steps (docs/design.md OPS-11): a row for each deferred step of each
 * migration that has them, and one for its cleanup, with where it stands, how many times its work was
 * started, its last error, and its start and end. It is a working table, written only by its store
 * (App\Services\Database\DeferredStepStore). It comes before every migration that could have steps, so
 * their steps always have somewhere to be recorded.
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
        Schema::create('migration_steps', function (Blueprint $table): void {
            $table->id();
            // The migration's name, as Laravel's migration record names it.
            $table->text('migration');
            // step or cleanup (App\Enums\DeferredStepKind).
            $table->text('kind');
            // The step's place in its migration's list, from 1; 0 for the cleanup.
            $table->integer('position');
            $table->text('description');
            // waiting, running, succeeded or failed (App\Enums\DeferredStepState).
            $table->text('state');
            $table->integer('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampsTz();

            $table->unique(['migration', 'kind', 'position']);
        });
    }
};
