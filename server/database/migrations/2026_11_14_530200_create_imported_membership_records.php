<?php

/*
 * What an import source says of each record of a membership it gives (docs/design.md MIG-2, MIG-23, and
 * the rulings on who is a member, a membership's history and automatic renewal): one row for each record,
 * placed here or not, keyed by the source and the source's own id for the record, holding the source's ids
 * of its person and its plan, its last paid day, whether it is in force, the first day the person ever
 * became a member and whether it renews automatically, each as the source gives it. Each run brings it up
 * to date. Nothing acts on it and no operation answers it yet, so the first day joined and automatic
 * renewal are kept from the first run for the steps that will read them. A record, audited, with a public
 * id; no column has a default and no foreign key acts by itself (R51).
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
        // The plugins' table, by the name it has: a database the rename of providers to plugins has not reached yet still calls it providers, and the rename keeps the reference.
        $plugins = Schema::hasTable('plugins') ? 'plugins' : 'providers';
        Schema::create('imported_membership_records', function (Blueprint $table) use ($plugins): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('plugin_id')->constrained($plugins);
            $table->text('source_reference');
            $table->text('person_reference');
            $table->text('plan_reference');
            $table->date('paid_through')->nullable();
            $table->boolean('in_force');
            $table->date('member_since')->nullable();
            $table->boolean('renews_automatically')->nullable();
            $table->timestampsTz(6);

            $table->unique(['plugin_id', 'source_reference']);
        });
    }
};
