<?php

/*
 * An index for the audit trail's filter by where the work that acted started (docs/design.md AUD-7, AUD-4):
 * people and keys, through a request or the command line, or the system, through a job or an import. The
 * people's acts are a small part of the trail, so a page's count reads them from the index and not from the
 * whole table. It ends in the trail's order, newest first by its place in the chain.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the index.
     */
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table): void {
            $table->index(['actor_origin', 'sequence']);
        });
    }
};
