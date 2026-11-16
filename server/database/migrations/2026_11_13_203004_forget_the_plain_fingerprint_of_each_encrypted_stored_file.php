<?php

/*
 * The fingerprint of a stored file's plain bytes is empty exactly for a file kept encrypted (docs/design.md
 * SEC-4, AUD-9): a row written before the column could be empty loses its fingerprint through the audit
 * path, as the system's doing, and a check holds every later row to it, so no write can put one back. An
 * audit entry written before keeps what it says, since the trail is never rewritten.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Files\StoredFiles;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:forgetPlainFingerprintsOfEncryptedFiles';

    /**
     * Empty the fingerprint of each file kept encrypted, and hold every row to that.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): int => app(StoredFiles::class)->forgetPlainFingerprints());
        DB::statement('ALTER TABLE stored_files ADD CONSTRAINT stored_files_plain_fingerprint_only_in_plain CHECK ((encrypted_key IS NULL) = (sha256 IS NOT NULL))');
    }
};
