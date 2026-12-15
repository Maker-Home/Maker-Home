<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Contracts\NamedLock;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\System\OrganizationLogo;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\System\OrganizationLogoRefused;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The organization's logo (docs/design.md OPS-9, SEC-17), which every page's header and the sign-in pages
 * draw in place of its name: kept, replaced, removed and given through the stored files as a program's
 * picture is, under the purpose {@see PURPOSE}, whose file belongs to its {@see OrganizationLogo} record. It
 * takes a PNG, a JPEG or a WebP picture of at most {@see MAX_BYTES} bytes and {@see MAX_SIDE} pixels on a
 * side. Its type is decided from its bytes, so an SVG is refused, and its width and height are read from its
 * own header ({@see PictureMeasure}); it is not decoded, so it is kept as it was sent, its transparency with
 * it.
 *
 * There is at most one. A logo set in place of another is a new record with a new id, and the earlier
 * record loses its file and then goes, in the same change, so a logo's bytes never change under its id. The
 * organization has no row to lock, so every change takes the named lock {@see LOCK} in its transaction.
 *
 * A logo is not personal data: its purpose names no class of a person and is not kept encrypted.
 */
final readonly class OrganizationLogos
{
    /** The purpose of the stored files a logo is kept under. */
    public const string PURPOSE = 'organizationLogo';

    /** The named lock every change of the logo takes. */
    public const string LOCK = 'organizationLogo';

    /** The largest logo taken, in bytes: every page draws it, and the sign-in pages fetch it uncached. */
    public const int MAX_BYTES = 1_000_000;

    /** The most pixels a logo has on a side, as a picture's. */
    public const int MAX_SIDE = 8192;

    /** How long a change waits for another change of the logo, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  \Closure(): StoredFiles  $files  Keeps, gives and removes the logo, made only when a file is
     *                                          asked for, so a part that takes this as it is made never
     *                                          makes the store early.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  The lock every change takes.
     */
    public function __construct(
        private \Closure $files,
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
    ) {}

    /**
     * The store of files.
     */
    private function files(): StoredFiles
    {
        return ($this->files)();
    }

    /**
     * The purpose a logo is kept under, which the part declares once: no person's, so no class and no
     * encryption.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, OrganizationLogo::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], self::MAX_BYTES, false);
    }

    /**
     * The largest logo taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files()->largestBytes(self::PURPOSE);
    }

    /**
     * Set the organization's logo, in place of the one it had.
     *
     * @param  \SplFileObject  $logo  The picture, read once from its start.
     * @return array{0: OrganizationLogo, 1: StoredFile}|FileRefused|Refusal The logo and its file; refused
     *                                                                       for its type, its size, its
     *                                                                       width and height, or as empty;
     *                                                                       a refusal with code
     *                                                                       `unavailable` when no storage
     *                                                                       plugin can take it now or
     *                                                                       another change holds the lock
     *                                                                       past the wait; and nothing
     *                                                                       changed, no audit entry either.
     */
    public function set(\SplFileObject $logo): array|FileRefused|Refusal
    {
        $measured = new PictureMeasure(self::MAX_BYTES, self::MAX_SIDE, self::MAX_SIDE)->of($logo);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($logo, $measured): array {
                $this->lock();
                $earlier = $this->current();
                // A picture not measured is empty or too large, which the stored files refuse below.
                [$width, $height] = $measured ?? [1, 1];
                $record = new OrganizationLogo(['width' => $width, 'height' => $height]);
                $record->save();
                $kept = $this->files()->keep(self::PURPOSE, $record, $logo);
                if (! $kept instanceof StoredFile) {
                    // Undone whole, the record and its audit entries with it.
                    throw new OrganizationLogoRefused($kept);
                }
                if ($earlier !== null) {
                    $this->removeRecord($earlier);
                }

                return [$record, $kept];
            });
        } catch (OrganizationLogoRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Remove the organization's logo: its file, then its record.
     *
     * @return true|Refusal A refusal with code `notFound` where there is none; `unavailable` where another
     *                      change holds the lock past the wait.
     */
    public function remove(): true|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function (): true|Refusal {
                $this->lock();
                $logo = $this->current();
                if ($logo === null) {
                    return StandardRefusals::notFound();
                }
                $this->removeRecord($logo);

                return true;
            });
        } catch (OrganizationLogoRefused $refused) {
            return $refused->refusal instanceof Refusal ? $refused->refusal : StandardRefusals::busy();
        }
    }

    /**
     * The organization's logo with its file, read in two statements, or null where there is none.
     *
     * @return array{0: OrganizationLogo, 1: StoredFile}|null
     */
    public function now(): ?array
    {
        $logo = $this->current();
        if ($logo === null) {
            return null;
        }
        $file = StoredFile::query()->where('purpose', self::PURPOSE)->where('owner_id', $logo->id)->first();

        return $file === null ? null : [$logo, $file];
    }

    /**
     * The logo by its id, or null where it is not the logo now: one replaced or removed is not found, as one
     * that never was.
     *
     * @param  string  $publicId  The logo's id.
     */
    public function find(string $publicId): ?OrganizationLogo
    {
        return OrganizationLogo::query()->where('public_id', $publicId)->first();
    }

    /**
     * A logo as an answer: the file, with the stored files' own headers.
     *
     * @param  OrganizationLogo  $logo  The logo.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where its file is gone;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(OrganizationLogo $logo): StoredFileDownload|Refusal
    {
        $files = $this->files()->of(self::PURPOSE, $logo);
        if ($files === []) {
            return StandardRefusals::notFound();
        }

        return $this->files()->download(self::PURPOSE, $logo, $files[0]->public_id, 'logo');
    }

    /**
     * Remove a logo's file and then its record, inside the caller's transaction.
     *
     * @param  OrganizationLogo  $logo  The logo.
     */
    private function removeRecord(OrganizationLogo $logo): void
    {
        $this->files()->removeAllOf(self::PURPOSE, $logo);
        $logo->delete();
    }

    /**
     * The logo's record, or null where there is none.
     */
    private function current(): ?OrganizationLogo
    {
        return OrganizationLogo::query()->orderByDesc('id')->first();
    }

    /**
     * Take the named lock for the rest of the transaction, so changes of the logo take turns.
     *
     * @throws OrganizationLogoRefused When another change holds it past the wait, answered as busy.
     */
    private function lock(): void
    {
        if (! $this->locks->acquireForTransaction(self::LOCK, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
            throw new OrganizationLogoRefused(StandardRefusals::busy());
        }
    }
}
