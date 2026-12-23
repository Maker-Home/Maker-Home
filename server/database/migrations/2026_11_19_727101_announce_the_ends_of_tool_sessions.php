<?php

/*
 * Which tool sessions had their end announced (ACC-9, `docs/reference/pluginsAndHooks.md`):
 * `tool_session_end_announcements`, a working table, one row for each session whose `session.ended` was
 * announced, written in the transaction that announces it, so a session's end is announced once whether a
 * scan off, the reader, a stop or the job that finds a session past its limit with no end heard comes
 * first. A session's state is never read from here (P6). It names a session, not a person, so a merge moves
 * none of its rows.
 *
 * The partial index finds the sessions with no end heard by their limit, for that job.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of claims, and index the sessions with no end heard by their limit.
     */
    public function up(): void
    {
        Schema::create('tool_session_end_announcements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tool_session_id')->unique()->constrained('tool_sessions');
            $table->timestampTz('announced_at', 6);
        });
        DB::statement('CREATE INDEX tool_sessions_unended_by_limit ON tool_sessions (ends_by) WHERE ended_at IS NULL');
    }
};
