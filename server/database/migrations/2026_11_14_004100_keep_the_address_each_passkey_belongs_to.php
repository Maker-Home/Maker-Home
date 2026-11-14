<?php

/*
 * A passkey or security key belongs to the address it was made at, and its record says which
 * (docs/design.md SEC-2, R274): a first-party frontend's, or the server's own, as an origin in canonical
 * form. A check offers and accepts only the passkeys of the address it is made at. Every passkey stored
 * before this was made on the server's own pages, so each is marked with the server's own address. The
 * column is added open, filled, and then closed, since no column of a record table has a database
 * default (R51).
 */

declare(strict_types=1);

use App\Support\FirstParty\FrontendOrigin;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the column and mark the passkeys already stored with the server's own address.
     *
     * @throws LogicException Where the server's configured address is not an origin.
     */
    public function up(): void
    {
        $server = FrontendOrigin::ofAddress((string) config('app.url'))?->text()
            ?? throw new LogicException('The server\'s address is an origin.');
        Schema::table('passkeys', function (Blueprint $table): void {
            $table->text('origin')->nullable();
        });
        DB::statement('UPDATE passkeys SET origin = ?', [$server]);
        Schema::table('passkeys', function (Blueprint $table): void {
            $table->text('origin')->nullable(false)->change();
        });
    }
};
