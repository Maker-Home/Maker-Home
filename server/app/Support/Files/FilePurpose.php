<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Files\StoredFileType;
use App\Support\Secrets\KeyPurpose;
use Illuminate\Database\Eloquent\Model;

/**
 * What a part keeps files for (docs/design.md SEC-17, CNT-3, decision 51 of the plan): a person's photo,
 * a page's file, an export. The part that owns the purpose declares it once, in its service provider,
 * through {@see FilePurposes}: the type of record each such file belongs to, the types it takes, the
 * largest file it takes, whether its files are kept encrypted and, where they are, whether each file's
 * own key is kept under a derived key of the purpose's own. A file of a purpose is never reached
 * without its record, so the operation that serves it asks the permission function about that record.
 */
final readonly class FilePurpose
{
    /**
     * @param  string  $key  The purpose's name, lowerCamelCase and unique across the system:
     *                       `personPhoto`, `pageFile`.
     * @param  class-string<Model&AuditedRecord>  $owner  The record each of its files belongs to.
     * @param  list<StoredFileType>  $types  The types it takes, in the order a file is matched to them.
     * @param  int  $maxBytes  The largest file it takes, in bytes.
     * @param  bool  $encrypted  Whether its files are kept encrypted under a key of their own, itself
     *                           kept under the keyring (SEC-4, SEC-64).
     * @param  ?VisibilityClass  $visibility  For a purpose whose record is a person's (the person, or a
     *                                        {@see RecordOfPerson}), the class a caller must see of that
     *                                        person to be answered one of its files (SEC-10); the API layer
     *                                        answers a person's file only where its purpose declares one.
     *                                        Null for a purpose whose record is no person's.
     * @param  ?KeyPurpose  $keyPurpose  For a purpose kept encrypted, the keyring's purpose its files' own
     *                                   keys are kept under, a derived key of its own (SEC-4, SEC-35); null
     *                                   for the one every other file's key is kept under.
     *
     * @throws \InvalidArgumentException When the name is not lowerCamelCase, no type is given or the
     *                                   largest size is below one byte.
     */
    public function __construct(
        public string $key,
        public string $owner,
        public array $types,
        public int $maxBytes,
        public bool $encrypted,
        public ?VisibilityClass $visibility = null,
        public ?KeyPurpose $keyPurpose = null,
    ) {
        if (preg_match('/^[a-z][A-Za-z0-9]{0,63}$/', $key) !== 1) {
            throw new \InvalidArgumentException("A file purpose's name is lowerCamelCase.");
        }
        if ($types === [] || $maxBytes < 1) {
            throw new \InvalidArgumentException("The file purpose {$key} takes at least one type and at least one byte.");
        }
    }

    /**
     * Whether it takes a type.
     *
     * @param  StoredFileType  $type  The type.
     */
    public function takes(StoredFileType $type): bool
    {
        return in_array($type, $this->types, true);
    }
}
