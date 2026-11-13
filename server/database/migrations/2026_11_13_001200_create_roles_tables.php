<?php

/*
 * The roles and who holds them (docs/design.md PRM-2 to PRM-7, D58, D141): a role is a level in each
 * area and the permissions that stand apart which it carries; a given role is one person's holding of
 * one role, with an optional end, and who gave it. Every table is a record, audited, with a public id;
 * no column has a default and no foreign key acts by itself (R51).
 *
 * A level is kept in one column per area, held to the four levels by a check, so a role always says
 * all eight. A retired role keeps its row beside its audit entries and its holdings' history. Ending a
 * holding sets its end to the moment it was ended, so what a person held when is read from the rows
 * and the trail alike. Nothing derived is stored: what a person may do, and when a role was last used,
 * are worked out when asked.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The areas, each a column of its level. */
    private const array AREAS = ['members', 'money', 'events', 'certifications', 'access', 'messages', 'reports', 'system'];

    /**
     * Make the tables and the checks that hold their rules.
     */
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->text('name');
            foreach (self::AREAS as $area) {
                $table->text($area.'_level');
            }
            $table->timestampTz('retired_at', 6)->nullable();
            $table->timestampsTz(6);
        });
        foreach (self::AREAS as $area) {
            DB::statement("ALTER TABLE roles ADD CONSTRAINT roles_{$area}_level_known CHECK ({$area}_level IN ('none', 'view', 'work', 'manage'))");
        }

        Schema::create('role_permissions_apart', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('role_id')->constrained('roles');
            $table->text('permission');
            $table->timestampsTz(6);

            $table->unique(['role_id', 'permission']);
        });

        Schema::create('role_grants', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->foreignId('role_id')->constrained('roles');
            $table->foreignId('given_by_person_id')->nullable()->constrained('people');
            $table->timestampTz('ends_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index('person_id');
            $table->index('role_id');
        });
    }
};
