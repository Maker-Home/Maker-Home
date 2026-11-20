<?php

/*
 * The permissions that stand apart from the levels which a certification carries (docs/design.md PRM-3),
 * one row each, the shape of `role_permissions_apart`: a record, audited, with a public id, a certification
 * carrying each at most once. It is a table of its own, so no built table is renamed. No column has a
 * default and no reference acts by itself (R51). Safe to run again.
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
        if (Schema::hasTable('certification_permissions_apart')) {
            return;
        }
        Schema::create('certification_permissions_apart', static function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('certification_id')->constrained('certifications');
            $table->text('permission');
            $table->timestampsTz(6);

            $table->unique(['certification_id', 'permission']);
        });
    }
};
