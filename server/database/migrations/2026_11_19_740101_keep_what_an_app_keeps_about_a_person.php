<?php

/*
 * What an app keeps about a person (docs/design.md API-27): one JSON object for one app and one person,
 * which the server stores and gives back and reads no meaning into. A row names the person and the app,
 * the registered client, by its public id; a person has at most one row for an app, and a row with
 * nothing kept is not there.
 *
 * Like every record table, it has no default but its key and public id, and its references act on
 * nothing (R51): a client is removed by being revoked and is never deleted, and removing it removes its
 * rows through the audit path.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table.
     */
    public function up(): void
    {
        Schema::create('app_data', function (Blueprint $table): void {
            $table->id();
            $table->text('public_id')->unique();
            $table->foreignId('person_id')->constrained('people');
            $table->text('client_id');
            $table->jsonb('data');
            $table->timestampsTz(6);

            $table->foreign('client_id')->references('public_id')->on('oauth_clients');
            $table->unique(['person_id', 'client_id']);
            $table->index('client_id');
        });
    }
};
