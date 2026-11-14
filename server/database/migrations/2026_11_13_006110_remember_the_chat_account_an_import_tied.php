<?php

/*
 * The chat account an import last tied a person to, kept on the link of the person's record
 * (docs/design.md SLK-2, R78, MIG-2): so that an account an admin untied by hand after the import tied
 * it is known as such and not tied again from the same record, while a different account the source
 * names later is tied as before. Null where the import has tied none. It is the transport's own id for
 * the account, sensitive as the tie itself is.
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
        Schema::table('import_links', function (Blueprint $table): void {
            $table->text('tied_chat_account')->nullable();
        });
    }
};
