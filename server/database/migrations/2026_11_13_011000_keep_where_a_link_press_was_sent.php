<?php

/*
 * A link of the sign-in pages keeps where the press that used it sent the browser (docs/design.md
 * SEC-20, R96): `sign_in_links.went_to`, the path and query on this server a press that signed the
 * browser in sent it on to (the authorization address a client sent it from, or a sign-in page), so a
 * second press from that browser moments later is sent there too, whatever its browser session still
 * holds. Null until a press signs a browser in with the link, and for every link used otherwise.
 *
 * The column is added open, with no default, since no column of a record table has one (R51).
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
        Schema::table('sign_in_links', function (Blueprint $table): void {
            $table->text('went_to')->nullable();
        });
    }
};
