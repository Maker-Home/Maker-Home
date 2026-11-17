<?php

/*
 * The class pass on the access record (docs/design.md EVT-37, ACC-13): access_records gains
 * class_pass_id, the class pass shown at that check, which names its registration and so its class. It
 * is set only where the credential's type is a class pass, and never for another type. Rows written
 * before this change name none. A row is never changed, so a pass replaced later changes no row.
 *
 * Like every reference of a record table, it acts on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column, its index and the check that only a class pass names one.
     */
    public function up(): void
    {
        Schema::table('access_records', function (Blueprint $table): void {
            $table->foreignId('class_pass_id')->nullable()->constrained('class_passes');

            $table->index(['class_pass_id', 'checked_at']);
        });
        DB::statement("ALTER TABLE access_records ADD CONSTRAINT access_records_class_pass_with_its_type CHECK (class_pass_id IS NULL OR credential_type = 'classPass')");
    }
};
