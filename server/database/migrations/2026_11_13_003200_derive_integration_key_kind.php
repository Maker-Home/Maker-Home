<?php

/*
 * The integration keys part (docs/design.md API-22, API-17, P6): a key's kind follows from the
 * permissions it was given, so the stored kind is dropped. Nothing read it, and keeping it beside the
 * permissions let the two disagree. The kind is worked out when asked (IntegrationKeyKind::of()), and
 * making a key refuses permissions that fit no kind. The audit entries that named the kind stay as
 * written.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drop the stored kind.
     */
    public function up(): void
    {
        Schema::table('integration_keys', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
