<?php

/*
 * An item's pictures (docs/design.md SVC-1, POR-20, SEC-17): `item_pictures`, the record each picture of an
 * item belongs to in the stored files, with its place in the item's order and the width and height its
 * header gave when it was kept. An item has at most six, at the places nought to five, one picture at each
 * place; the place is checked at the end of the change, so a change that moves the pictures may pass
 * through two at one place. The picture's file is the stored files', which name this record as its owner.
 * Like every record table, none has a default but its key and public id, and its reference acts on
 * nothing (R51).
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('item_pictures', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('item_id')->constrained('items');
            $table->smallInteger('position');
            $table->integer('width');
            $table->integer('height');
            $table->timestampsTz(6);
        });
        DB::statement('ALTER TABLE item_pictures ADD CONSTRAINT item_pictures_position_of_six CHECK (position >= 0 AND position < 6)');
        DB::statement('ALTER TABLE item_pictures ADD CONSTRAINT item_pictures_size_above_nothing CHECK (width > 0 AND height > 0)');
        DB::statement('ALTER TABLE item_pictures ADD CONSTRAINT item_pictures_position_own_within_item UNIQUE (item_id, position) DEFERRABLE INITIALLY DEFERRED');
    }
};
