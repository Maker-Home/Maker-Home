<?php

/*
 * Access cards' numbers are digested under a secret of their own (docs/design.md ACC-6, SEC-64), kept
 * encrypted in a working table of one row, `access_card_digest_keys`, so a replacement of the master key
 * leaves every card's digest as it was: each card is still matched, and no number can be assigned to a
 * second person meanwhile. Its first value is the key the digests were made under before, derived from
 * the master key the install holds as it runs, so no stored digest changes.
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
        Schema::create('access_card_digest_keys', function (Blueprint $table): void {
            $table->text('name')->primary();
            $table->text('encrypted_key');
        });
        $keyring = app(Keyring::class);
        DB::table('access_card_digest_keys')->insert([
            'name' => 'numbers',
            'encrypted_key' => $keyring->encrypt(new KeyPurpose('accessCardDigestKey', 1), $keyring->derivedKey(new KeyPurpose('accessCardNumberDigests', 1))),
        ]);
    }
};
