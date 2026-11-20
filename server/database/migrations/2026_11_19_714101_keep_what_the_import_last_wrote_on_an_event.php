<?php

/*
 * An import leaves an event that was changed here (docs/design.md MIG-6, MIG-25): each event's link keeps,
 * in `import_links.written_digest`, a digest of what the import last wrote on the event, so a run can tell
 * an event changed here since from one it may bring up to date. A link with none is read as not changed.
 * Until this is applied, no digest is kept and a run brings every linked event up to date. Safe to run
 * again.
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
        if (! Schema::hasColumn('import_links', 'written_digest')) {
            Schema::table('import_links', static function (Blueprint $table): void {
                $table->text('written_digest')->nullable();
            });
        }
    }
};
