<?php

/*
 * Whether a certification requires an identity check (docs/design.md CERT-15, MEM-18): one that does is
 * granted only to a person whose check is on record. Every certification made before is not one; the
 * column then keeps no default, since a certification's is set where it is made.
 * Whether a person's check is on record is read from their identity checks, and kept nowhere else.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add whether a certification requires an identity check.
     */
    public function up(): void
    {
        Schema::table('certifications', function (Blueprint $certifications): void {
            $certifications->boolean('requires_id_check')->default(false);
        });
        DB::statement('ALTER TABLE certifications ALTER COLUMN requires_id_check DROP DEFAULT');
    }
};
