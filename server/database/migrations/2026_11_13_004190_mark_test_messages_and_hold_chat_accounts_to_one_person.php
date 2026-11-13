<?php

/*
 * Two facts of the notifications part (docs/design.md NTF-1, MSG-8, SLK-2, R78, R81).
 *
 * A message records whether it was a test an admin sent themselves, a fact nothing else holds: a test is
 * shown as one on the person's page and counts toward no cap. Every message recorded before was a real
 * one, so the column is filled with false and then required; like every column of a record table it has
 * no default, and the model writes it.
 *
 * A chat account belongs to one person: the account at one transport is unique, so two people can never
 * be tied to it and receive each other's direct messages. The unique index on person and transport
 * stays, one account a person at each transport.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and the index.
     */
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->boolean('test')->nullable();
        });
        DB::statement('UPDATE messages SET test = false');
        DB::statement('ALTER TABLE messages ALTER COLUMN test SET NOT NULL');

        Schema::table('chat_accounts', function (Blueprint $table): void {
            $table->unique(['provider_id', 'account']);
        });
    }
};
