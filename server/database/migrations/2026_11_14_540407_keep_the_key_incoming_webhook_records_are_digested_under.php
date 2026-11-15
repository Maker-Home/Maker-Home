<?php

/*
 * The webhook queue's record keys are digested under a secret of their own (docs/design.md INT-9, R352,
 * SEC-64), kept encrypted in a working table of one row, so a replacement of the master key leaves every
 * record's digest as it was: the calls about one record, waiting, failed or still to come, keep one
 * digest, and a failed one still holds the later ones. Its first value is the key the digests were made
 * under before, derived from the master key the install holds as it runs, so no stored or queued digest
 * changes.
 */

declare(strict_types=1);

use App\Support\Secrets\KeyPurpose;
use App\Support\Secrets\Keyring;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Make the table and keep the key the digests are made under now.
     */
    public function up(): void
    {
        Schema::create('incoming_webhook_digest_keys', function (Blueprint $table): void {
            $table->text('name')->primary();
            $table->text('encrypted_key');
        });
        $keyring = app(Keyring::class);
        DB::table('incoming_webhook_digest_keys')->insert([
            'name' => 'recordKeys',
            'encrypted_key' => $keyring->encrypt(new KeyPurpose('incomingWebhookDigestKey', 1), $keyring->derivedKey(new KeyPurpose('incomingWebhookRecordKeys', 1))),
        ]);
    }
};
