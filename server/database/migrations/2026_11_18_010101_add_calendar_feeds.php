<?php

/*
 * The private calendar feeds (docs/design.md EVT-14, API-23): `calendar_feeds`, a record, one row a person
 * at most, which says that the person has a feed address and when it was made.
 *
 * The address holds a secret, which is stored nowhere: the row keeps its fingerprint alone, the SHA-256
 * of the whole secret in hexadecimal, unique among every row. Making a new address deletes the row before
 * and makes a new one, through the audit path, so the old address stops at once. Like every record table,
 * it has no default but its key and public id, and its reference acts on nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table of feeds.
     */
    public function up(): void
    {
        Schema::create('calendar_feeds', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->unique()->constrained('people');
            $table->text('fingerprint')->unique();
            $table->timestampsTz(6);
        });
        DB::statement("ALTER TABLE calendar_feeds ADD CONSTRAINT calendar_feeds_fingerprint_shape CHECK (fingerprint ~ '^[0-9a-f]{64}$')");
    }
};
