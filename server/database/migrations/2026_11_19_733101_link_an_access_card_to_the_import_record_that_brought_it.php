<?php

/*
 * The import source's record that brought an access card (docs/design.md MIG-2, ACC-6): `access_cards`
 * gains `import_link_id`, nullable, the link of the record whose card the import assigned, and
 * `import_field`, the import's field of that record the card's number was in (`accessCard` or
 * `secondAccessCard`), so a number that field names later in its place replaces it; both null for a card
 * assigned here, and both set or both null. No foreign key acts (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns, the link's foreign key and its index, and hold that they fit together.
     */
    public function up(): void
    {
        Schema::table('access_cards', function (Blueprint $table): void {
            $table->foreignId('import_link_id')->nullable()->constrained('import_links');
            $table->index('import_link_id');
            $table->text('import_field')->nullable();
        });
        DB::statement("ALTER TABLE access_cards ADD CONSTRAINT access_cards_import_field CHECK (import_field IN ('accessCard', 'secondAccessCard'))");
        DB::statement('ALTER TABLE access_cards ADD CONSTRAINT access_cards_import_link_and_field CHECK ((import_link_id IS NULL) = (import_field IS NULL))');
    }
};
