<?php

/*
 * The frontend a hook came through (docs/design.md API-13, INT-7). A hook announced in a call through a
 * first-party frontend's key keeps that key's public id, `hook_outbox.frontend_key`, and the origin the
 * frontend stated for itself once checked, `hook_outbox.frontend_origin`, each null for none, so a listener
 * that sends a link lands it on that frontend. No delivery carries them.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the columns.
     */
    public function up(): void
    {
        Schema::table('hook_outbox', function (Blueprint $table): void {
            $table->text('frontend_key')->nullable();
            $table->text('frontend_origin')->nullable();
        });
    }
};
