<?php

/*
 * A frontend's key that holds the mark of a first-party frontend names the one client it serves
 * (docs/design.md API-17, API-13, SEC-54): every address such a key can cause to be used is that
 * client's own, and the code it is given is for that client alone. integration_keys gains client_id, the
 * public id of that client, set when the key is made and never changed, and null for every other key,
 * so every key on file stays as it is. A client is removed by being revoked and is never deleted, so the
 * reference neither cascades nor sets null (R51). No default (R51).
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
        Schema::table('integration_keys', function (Blueprint $table): void {
            $table->text('client_id')->nullable();
            $table->foreign('client_id')->references('public_id')->on('oauth_clients');
        });
    }
};
