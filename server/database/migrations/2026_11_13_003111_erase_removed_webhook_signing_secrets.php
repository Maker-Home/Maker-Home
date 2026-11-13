<?php

/*
 * A removed outgoing webhook subscription keeps no signing secret (docs/design.md INT-8, R65): the change
 * that removes it erases the secret, so webhook_subscriptions.encrypted_signing_secret may now be null,
 * and is null exactly where the subscription was removed by that change. A row removed before keeps the
 * secret it had; nothing signs with it, and the re-encryption of secrets reads only live subscriptions.
 */

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Let the signing secret be erased.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE webhook_subscriptions ALTER COLUMN encrypted_signing_secret DROP NOT NULL');
    }
};
