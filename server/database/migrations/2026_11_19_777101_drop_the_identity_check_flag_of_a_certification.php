<?php

/*
 * The ID check is a requirement of a list like any other (docs/design.md CERT-15, ACC-30): an area lists it, or a
 * certification does, and the grant judges the joined list. The flag that made one certification ask for it,
 * `certifications.requires_id_check`, is dropped.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the flag.
     */
    public function up(): void
    {
        Schema::table('certifications', static function (Blueprint $table): void {
            $table->dropColumn('requires_id_check');
        });
    }
};
