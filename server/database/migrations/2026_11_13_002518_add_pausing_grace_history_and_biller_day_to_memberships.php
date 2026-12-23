<?php

/*
 * Four facts the memberships records lacked, and the key of the once-only claim on an announcement
 * (MEM-3, MEM-8, MEM-17, MIG-14, MIG-23, R66, `docs/reference/pluginsAndHooks.md`).
 *
 * - A plan says whether its memberships may be paused (`allows_pause`, MEM-8). A plan made before this
 *   was kept is marked as allowing it, which is what held for it until now.
 * - A plan's grace period is kept with the day it began to apply (MEM-17): the plan holds the grace that
 *   applies now with that day (`grace_applies_from`), and each earlier one is a row of
 *   `plan_grace_periods`, a record, with the day it began. Standing for a day reads the grace that held
 *   on that day. A plan on file is given the day its row was made, in UTC, as the day its grace began.
 * - A plan's price is never below nothing.
 * - A membership keeps the day its present biller took charge of it (`biller_since`, R66), written when
 *   it is made and by whatever changes who bills it; nothing dated before that day is announced. A
 *   membership on file is given the day its row was made, in UTC.
 *
 * The claim that a change of standing was announced (`membership_announcements`, a working table) was
 * keyed by the day the change fell on, which a later fact can move. It is keyed now by what the change
 * follows from (`follows`): the membership itself for a start or an end, the paid-through day for grace
 * and a lapse, the pause's first day for a pause and its resumption. A claim made before this keeps its
 * day in that key.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns and the table, fill what is on file, and rekey the claims.
     */
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->boolean('allows_pause')->nullable();
            $table->date('grace_applies_from')->nullable();
        });
        DB::statement("UPDATE plans SET allows_pause = true, grace_applies_from = (created_at AT TIME ZONE 'UTC')::date");
        DB::statement('ALTER TABLE plans ALTER COLUMN allows_pause SET NOT NULL');
        DB::statement('ALTER TABLE plans ALTER COLUMN grace_applies_from SET NOT NULL');
        DB::statement('ALTER TABLE plans ADD CONSTRAINT plans_price_not_negative CHECK (price_amount >= 0)');

        Schema::create('plan_grace_periods', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plan_id')->constrained('plans');
            $table->bigInteger('grace_period_seconds');
            $table->date('applies_from');
            $table->timestampsTz(6);

            $table->index('plan_id');
        });
        DB::statement('ALTER TABLE plan_grace_periods ADD CONSTRAINT plan_grace_periods_not_negative CHECK (grace_period_seconds >= 0)');

        Schema::table('memberships', function (Blueprint $table): void {
            $table->date('biller_since')->nullable();
        });
        DB::statement("UPDATE memberships SET biller_since = (created_at AT TIME ZONE 'UTC')::date");
        DB::statement('ALTER TABLE memberships ALTER COLUMN biller_since SET NOT NULL');

        Schema::table('membership_announcements', function (Blueprint $table): void {
            $table->text('follows')->nullable();
        });
        DB::statement("UPDATE membership_announcements SET follows = CASE WHEN hook = 'membership.started' THEN 'membership' ELSE 'day:' || on_day::text END");
        DB::statement('ALTER TABLE membership_announcements ALTER COLUMN follows SET NOT NULL');
        Schema::table('membership_announcements', function (Blueprint $table): void {
            $table->dropUnique(['membership_id', 'hook', 'on_day']);
            $table->unique(['membership_id', 'hook', 'follows']);
        });
    }
};
