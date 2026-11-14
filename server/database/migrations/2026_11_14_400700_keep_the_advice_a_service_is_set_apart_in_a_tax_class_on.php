<?php

/*
 * services.tax_class_advised_by (docs/design.md PAY-67, PAY-72): on whose advice a service's lines were set
 * apart in their tax class, required where that class is taxed, so a service's lines never become taxed
 * with no advice on record; null where the class is untaxed or the service is in its kind's class. The tax
 * table sets it with the class, and the service's audit entry carries it.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Keep the advice a service is set apart on.
     */
    public function up(): void
    {
        Schema::table('services', function (Blueprint $table): void {
            $table->text('tax_class_advised_by')->nullable();
        });
    }
};
