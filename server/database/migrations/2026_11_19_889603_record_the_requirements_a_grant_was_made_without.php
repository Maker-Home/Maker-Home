<?php

/*
 * A grant by hand made past the requirements a person did not meet records them (docs/design.md CERT-15):
 * `certification_grants.unmet_requirements`, each as it stood, and null for a grant made with every one met.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column.
     */
    public function up(): void
    {
        Schema::table('certification_grants', static function (Blueprint $table): void {
            $table->jsonb('unmet_requirements')->nullable();
        });
    }
};
