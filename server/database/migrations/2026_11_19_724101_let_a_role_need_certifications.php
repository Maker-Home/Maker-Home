<?php

/*
 * A role may need certifications (docs/design.md PRM-7, CERT-8, CERT-9): `role_needed_certifications`,
 * one row for each certification a role needs, the shape of `role_permissions_apart`: a record, audited,
 * with a public id, a role needing each at most once. No column has a default and no reference acts by
 * itself (R51). Whether a holding of the role counts is worked out from these rows at each call and never
 * stored (P6).
 *
 * `role_need_announcements` is working state: which holding of a role that carries the global admin
 * permission was announced, on which day, as kept working past a needed certification that stopped
 * counting, so each is announced once a day. It names the holding and the certification by row key alone,
 * with no foreign key, so a merge that folds a holding into another is never held up by a claim.
 *
 * A role's answer gains what it needs, so the answers kept for a repeat of making and changing a role,
 * which hold the shape of before, are forgotten.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createRole', 'changeRole'];

    /**
     * Make the two tables, and forget the kept answers of the shape of before.
     */
    public function up(): void
    {
        Schema::create('role_needed_certifications', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('role_id')->constrained('roles');
            $table->foreignId('certification_id')->constrained('certifications');
            $table->timestampsTz(6);

            $table->unique(['role_id', 'certification_id']);
            $table->index('certification_id');
        });
        Schema::create('role_need_announcements', static function (Blueprint $table): void {
            $table->bigInteger('role_grant_id');
            $table->bigInteger('certification_id');
            $table->date('announced_on');

            $table->primary(['role_grant_id', 'certification_id', 'announced_on']);
        });
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }
};
