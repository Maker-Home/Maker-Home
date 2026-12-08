<?php

declare(strict_types=1);

namespace App\Services\Violations;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Violations\Violation;
use App\Services\Files\StoredFiles;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use App\Support\Violations\ViolationFileRefused;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The files kept as evidence of a violation (docs/design.md VIO-2, SEC-17): pictures and PDFs, at most
 * {@see MOST} to a violation, kept encrypted as a private photo is kept, through the stored files under the
 * purpose {@see PURPOSE}, each belonging to its violation. A file's type is decided from its bytes. Every change
 * takes the violation's row for update, so the count that guards the limit cannot be raced, and a withdrawn
 * violation takes no change. A file goes with its violation and is read by the violation's own permission.
 */
final readonly class ViolationFiles
{
    /** The purpose of the stored files a violation's evidence is kept under. */
    public const string PURPOSE = 'violationFile';

    /** The most files a violation has. */
    public const int MOST = 10;

    /** The largest file taken, in bytes. */
    public const int MAX_BYTES = 10_000_000;

    /**
     * @param  StoredFiles  $files  Keeps, gives and removes the files.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     */
    public function __construct(
        private StoredFiles $files,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * The purpose the files are kept under, which the part declares once: encrypted, and read with the
     * violation, so no class of the person.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, Violation::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp, StoredFileType::Pdf], self::MAX_BYTES, true);
    }

    /**
     * The largest file taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files->largestBytes(self::PURPOSE);
    }

    /**
     * Add a file to a violation.
     *
     * @param  Violation  $violation  The violation.
     * @param  \SplFileObject  $content  The file, read once from its start.
     * @return StoredFile|FileRefused|Refusal The file kept; refused for its type, its size or as empty; a
     *                                        refusal with code `violationFileLimitReached` where the violation
     *                                        has ten, `violationWithdrawn` where it is withdrawn, or
     *                                        `unavailable` when no file can be kept now; nothing changed.
     */
    public function add(Violation $violation, \SplFileObject $content): StoredFile|FileRefused|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($violation, $content): StoredFile|Refusal {
                $locked = Violation::query()->whereKey($violation->id)->lockForUpdate()->firstOrFail();
                if ($locked->withdrawn_at !== null) {
                    return new Refusal(RefusalCode::ViolationWithdrawn, 'This violation is withdrawn, so it can\'t be changed.', 'The violation was withdrawn, and a withdrawn violation is not changed.');
                }
                if (count($this->files->of(self::PURPOSE, $locked)) >= self::MOST) {
                    return new Refusal(RefusalCode::ViolationFileLimitReached, 'A violation has at most ten files. Remove one before adding another.', 'The violation has as many files as a violation may have, '.self::MOST.'.');
                }
                $kept = $this->files->keep(self::PURPOSE, $locked, $content);
                if (! $kept instanceof StoredFile) {
                    throw new ViolationFileRefused($kept);
                }

                return $kept;
            });
        } catch (ViolationFileRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * The files of a violation, oldest first.
     *
     * @param  Violation  $violation  The violation.
     * @return list<StoredFile>
     */
    public function of(Violation $violation): array
    {
        return $this->files->of(self::PURPOSE, $violation);
    }

    /**
     * The files of some violations, in one read.
     *
     * @param  list<int>  $violationKeys  Their row keys.
     * @return array<int, list<StoredFile>> By the row key of those that hold one.
     */
    public function ofMany(array $violationKeys): array
    {
        return $violationKeys === [] ? [] : $this->files->ofOwners(self::PURPOSE, $violationKeys);
    }

    /**
     * One file of a violation, by its id; null for none of this violation's.
     *
     * @param  Violation  $violation  The violation.
     * @param  string  $fileId  The file's id as it arrived.
     */
    public function find(Violation $violation, string $fileId): ?StoredFile
    {
        foreach ($this->of($violation) as $file) {
            if ($file->public_id === $fileId) {
                return $file;
            }
        }

        return null;
    }

    /**
     * A file, as a download that nothing along the way may keep.
     *
     * @param  Violation  $violation  The violation.
     * @param  StoredFile  $file  One of its files.
     * @return StoredFileDownload|Refusal A refusal with code `unavailable` when it cannot be given now.
     */
    public function download(Violation $violation, StoredFile $file): StoredFileDownload|Refusal
    {
        return $this->files->download(self::PURPOSE, $violation, $file->public_id, 'violationEvidence');
    }

    /**
     * Remove a file of a violation not withdrawn.
     *
     * @param  Violation  $violation  The violation.
     * @param  StoredFile  $file  One of its files.
     * @return true|Refusal A refusal with code `violationWithdrawn` where it is withdrawn, or `notFound` for a file gone meanwhile.
     */
    public function remove(Violation $violation, StoredFile $file): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($violation, $file): true|Refusal {
            $locked = Violation::query()->whereKey($violation->id)->lockForUpdate()->firstOrFail();
            if ($locked->withdrawn_at !== null) {
                return new Refusal(RefusalCode::ViolationWithdrawn, 'This violation is withdrawn, so it can\'t be changed.', 'The violation was withdrawn, and a withdrawn violation is not changed.');
            }

            return $this->files->remove(self::PURPOSE, $locked, $file->public_id);
        });
    }
}
