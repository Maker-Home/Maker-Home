<?php

declare(strict_types=1);

namespace App\Services\IdentityChecks;

use App\Contracts\HookAnnouncer;
use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Files\StoredFileType;
use App\Enums\IdentityChecks\IdentityDocumentKeep;
use App\Models\Files\StoredFile;
use App\Models\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\Audit\AuditPath;
use App\Services\Files\StoredFiles;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\IdentityChecks\IdentityCheckSettings;
use App\Support\Refusal;
use App\Support\Secrets\KeyPurpose;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The image of an identity document (docs/design.md MEM-18, SEC-35, D114, D123, AUD-2): the one class that
 * keeps and opens one. An image belongs to the identity check it shows, one to a check, and is kept
 * through the stored files under the purpose {@see PURPOSE}, encrypted, each file under a key of its own
 * that is kept under a derived key of the purpose's own ({@see KEY_PURPOSE}), so the images' keys can be
 * replaced apart from every other file's. An image is taken only while the setting `identityDocumentKeep`
 * is `image`; under `record` none is taken. Keeping one asks the permission `members.identityDocument.set`
 * of the check, which a person holds for their own. A new image of a check takes the place of the one it
 * had, and each image kept is recorded on the check in the audit trail, by who kept it, with the file
 * before and after and the person it is for, so a replaced image is never silent.
 *
 * Opening one asks, in the same call, the permission `members.identityDocument.open` of the check, which
 * a person holds for their own, and a reauthentication; each opening is then recorded as a sensitive
 * read of the check, the person's own included, and announced as the hook `identityDocument.opened`, by
 * which the person is told. No other code opens the file. Nothing here writes an image's bytes to a log,
 * an audit entry, a hook or a job: the log and the hook name a check by its id alone.
 */
final readonly class IdentityDocumentImages
{
    /** The purpose of the stored files an image is kept under. */
    public const string PURPOSE = 'identityDocumentImage';

    /** The keyring's purpose an image's own key is kept under. */
    public const string KEY_PURPOSE = 'identityDocumentImageKeys';

    /** The largest image taken, in bytes. */
    public const int MAX_BYTES = 20_000_000;

    /** The operation that opens an image, whose reauthentication is asked. */
    public const string OPEN_OPERATION = 'readIdentityCheckImage';

    /**
     * @param  StoredFiles  $files  Keeps, gives and removes the image.
     * @param  ConnectionInterface  $database  The transaction an image is kept in.
     * @param  SettingsReader  $settings  Whether images are kept.
     * @param  PermissionAnswer  $permissions  Who may keep and open an image.
     * @param  ReauthenticationVerifier  $reauthentications  Whether an opening has its reauthentication.
     * @param  AuditPath  $audit  Records each image kept and each opening.
     * @param  HookAnnouncer  $hooks  Announces each opening.
     * @param  LoggerInterface  $log  Says that an image was kept or opened, by the check's id.
     */
    public function __construct(
        private StoredFiles $files,
        private ConnectionInterface $database,
        private SettingsReader $settings,
        private PermissionAnswer $permissions,
        private ReauthenticationVerifier $reauthentications,
        private AuditPath $audit,
        private HookAnnouncer $hooks,
        private LoggerInterface $log,
    ) {}

    /**
     * The purpose an image is kept under, which the part declares once: a photograph or a scan, kept
     * encrypted under the images' own derived key, given only to a caller who may see the person's name.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(
            self::PURPOSE,
            IdentityCheck::class,
            [StoredFileType::Jpeg, StoredFileType::Png, StoredFileType::Webp, StoredFileType::Pdf],
            self::MAX_BYTES,
            true,
            VisibilityClass::Name,
            self::keyPurpose(),
        );
    }

    /**
     * The keyring's purpose the images' own keys are kept under.
     */
    public static function keyPurpose(): KeyPurpose
    {
        return new KeyPurpose(self::KEY_PURPOSE, 1);
    }

    /**
     * The largest image taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files->largestBytes(self::PURPOSE);
    }

    /**
     * Why no image is taken now, or null while images are kept.
     *
     * @return ?Refusal A refusal with code `imageNotKept` while the setting keeps the record alone.
     */
    public function notTaken(): ?Refusal
    {
        if ($this->settings->text(IdentityCheckSettings::DOCUMENT_KEEP) === IdentityDocumentKeep::Image->value) {
            return null;
        }

        return new Refusal(
            RefusalCode::ImageNotKept,
            'Only the record of an identity check is kept here, so no image of the document is taken.',
            'The setting identityDocumentKeep is record, so no image is taken.',
        );
    }

    /**
     * Whether a caller may keep an image on a check: the permission `members.identityDocument.set` of
     * the check, which a person holds for their own.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  IdentityCheck  $check  The check.
     * @return true|Refusal A refusal with code `notFound` where the caller may not, exactly as for a check
     *                      that does not exist; `secondFactorNeeded` where only the caller's roles would
     *                      give it and their powers are not live.
     */
    public function mayAdd(Caller $caller, IdentityCheck $check): true|Refusal
    {
        return $this->permissions->forRecord($caller, Permission::MembersIdentityDocumentSet, $check);
    }

    /**
     * Keep an image of a check's document, in place of the one it had, under a lock on the check, so of
     * two sent at once each is kept in turn and one stays.
     *
     * @param  IdentityCheck  $check  The check.
     * @param  \SplFileObject  $image  The image, read once from its start.
     * @return StoredFile|FileRefused|Refusal The file kept; refused for its type, its size or as empty,
     *                                        and nothing changed; a refusal with code `imageNotKept` while
     *                                        images are not kept, and `unavailable` when no file can be
     *                                        kept now.
     */
    public function set(IdentityCheck $check, \SplFileObject $image): StoredFile|FileRefused|Refusal
    {
        $notTaken = $this->notTaken();
        if ($notTaken !== null) {
            return $notTaken;
        }

        return $this->database->transaction(function () use ($check, $image): StoredFile|FileRefused|Refusal {
            $locked = IdentityCheck::query()->whereKey($check->id)->lockForUpdate()->first();
            if ($locked === null) {
                return StandardRefusals::notFound();
            }
            $earlier = $this->files->of(self::PURPOSE, $locked);
            $kept = $this->files->keep(self::PURPOSE, $locked, $image);
            if (! $kept instanceof StoredFile) {
                return $kept;
            }
            foreach ($earlier as $file) {
                $this->files->remove(self::PURPOSE, $locked, $file->public_id);
            }
            $before = $earlier === [] ? null : $earlier[count($earlier) - 1]->public_id;
            $personId = Person::query()->whereKey($locked->person_id)->value('public_id');
            $this->audit->recordFileSet($locked, 'image', $before, $kept->public_id, is_string($personId) ? ['personId' => $personId] : []);
            $this->log->info('Identity document image kept', ['identityCheckId' => $locked->public_id]);

            return $kept;
        });
    }

    /**
     * Which of some checks have an image, in one read.
     *
     * @param  list<IdentityCheck>  $checks  The checks.
     * @return array<int, true> By the row keys of those that have one.
     */
    public function holders(array $checks): array
    {
        return $this->files->holders(self::PURPOSE, array_map(static fn (IdentityCheck $check): int => $check->id, $checks));
    }

    /**
     * Open a check's image for a caller: asked the permission of the check and a reauthentication here,
     * then recorded as a sensitive read of the check and announced, so the person is told.
     *
     * @param  Caller  $caller  Who is opening it.
     * @param  IdentityCheck  $check  The check.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the caller may not open the
     *                                    check's image or it has none, alike; `reauthenticationNeeded`
     *                                    where the caller gave none that counts; `secondFactorNeeded` where
     *                                    only a role would give it and its powers are not live;
     *                                    `unavailable` when it cannot be given now.
     */
    public function open(Caller $caller, IdentityCheck $check): StoredFileDownload|Refusal
    {
        $allowed = $this->permissions->forRecord($caller, Permission::MembersIdentityDocumentOpen, $check);
        if ($allowed !== true) {
            return $allowed;
        }
        if (! $this->reauthentications->hasReauthentication($caller, Reauthentication::Recent, self::OPEN_OPERATION, [$check->public_id])) {
            return StandardRefusals::reauthenticationNeeded();
        }
        $files = $this->files->of(self::PURPOSE, $check);
        $file = $files === [] ? null : $files[count($files) - 1];
        if ($file === null) {
            return StandardRefusals::notFound();
        }
        $download = $this->files->download(self::PURPOSE, $check, $file->public_id, 'identityDocument');
        if ($download instanceof Refusal) {
            return $download;
        }
        $this->audit->recordSensitiveRead($check);
        $personId = Person::query()->whereKey($check->person_id)->value('public_id');
        $this->hooks->announce(HookName::IdentityDocumentOpened, ['personId' => is_string($personId) ? $personId : null, 'identityCheckId' => $check->public_id]);
        $this->log->info('Identity document image opened', ['identityCheckId' => $check->public_id]);

        return $download;
    }
}
