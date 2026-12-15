<?php

/*
 * A passkey's record says how it was registered (docs/design.md SEC-70, SEC-2): whether the authenticator
 * verified the person when it made the credential, `passkeys.registered_with_user_verification`, and
 * whether the credential is discoverable as far as the browser said, `passkeys.discoverable`. Both take
 * null: a passkey registered before this was recorded holds null in both and signs nobody in, and a
 * browser that did not say whether its credential is discoverable leaves the second null.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the two columns.
     */
    public function up(): void
    {
        Schema::table('passkeys', function (Blueprint $table): void {
            $table->boolean('registered_with_user_verification')->nullable();
            $table->boolean('discoverable')->nullable();
        });
    }
};
