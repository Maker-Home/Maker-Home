<?php

/*
 * Who may grant a certification is the permission to grant it, within its limit, and nothing of the
 * certification itself (docs/design.md CERT-1, CERT-4). The switch `certifications.granted_by_hand` is dropped.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the switch.
     */
    public function up(): void
    {
        Schema::table('certifications', static function (Blueprint $table): void {
            $table->dropColumn('granted_by_hand');
        });
    }
};
