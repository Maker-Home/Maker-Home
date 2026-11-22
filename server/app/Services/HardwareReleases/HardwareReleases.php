<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Services\Files\StoredFiles;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\HardwareReleases\ReleaseRefused;
use App\Support\HardwareReleases\ReleaseVersion;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;

/**
 * The releases hardware takes from the server (docs/design.md HW-15, SEC-17): each a program for one type
 * at one version, kept through the stored files under the purpose {@see PURPOSE}, whose file belongs to its
 * {@see HardwareRelease} record and supplies its size and SHA-256. A program is an ELF file of at most
 * {@see MAX_BYTES} bytes, kept as it was sent, unencrypted: it is no person's and no secret, and the reader
 * checks it against its signed statement.
 *
 * A type has one release at each version as the hardware orders versions, which the database holds. A
 * release is never changed; it can be removed, and an order that names it goes with it.
 */
final readonly class HardwareReleases
{
    /** The purpose of the stored files a release's program is kept under. */
    public const string PURPOSE = 'hardwareReleaseProgram';

    /** The largest program taken, in bytes, below the 64 MiB a reader takes at most. */
    public const int MAX_BYTES = 25_000_000;

    /** PostgreSQL's code for a unique index refusing a row: a release of the type is on file at that version. */
    private const string UNIQUE_VIOLATION = '23505';

    /**
     * @param  \Closure(): StoredFiles  $files  Keeps and removes the programs, made only when a file is
     *                                          asked for, so a part that takes this as it is made never
     *                                          makes the store early.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  KeyColumns  $keyColumns  The columns that say who uploaded a release.
     */
    public function __construct(
        private \Closure $files,
        private ConnectionResolverInterface $connections,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * The purpose a program is kept under, which the part declares once: an ELF program, no person's, so
     * no class and no encryption.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, HardwareRelease::class, [StoredFileType::Elf], self::MAX_BYTES, false);
    }

    /**
     * Keep a release: its record, then its program, undone together where the program is refused.
     *
     * @param  HardwareType  $type  The type it is for.
     * @param  string  $version  Its version, numbered, kept as it is given.
     * @param  \SplFileObject  $program  The program, read once from its start.
     * @param  ActedBy  $by  Who uploads it: a person, or an integration key.
     * @return array{0: HardwareRelease, 1: StoredFile}|FileRefused|Refusal The release and its program; a
     *                                                                      refusal with code `notFound` for
     *                                                                      a type that takes no releases,
     *                                                                      `malformed` for a version on
     *                                                                      file for the type, 0.4 and 0.4.0
     *                                                                      being one, or `unavailable` when
     *                                                                      no storage plugin can take it
     *                                                                      now; refused for the program's
     *                                                                      type, its size, or as empty; and
     *                                                                      nothing kept, no audit entry
     *                                                                      either.
     *
     * @throws \InvalidArgumentException When the version is not numbered, which the caller checks first.
     */
    public function add(HardwareType $type, string $version, \SplFileObject $program, ActedBy $by): array|FileRefused|Refusal
    {
        if ($type->releases() === null) {
            return StandardRefusals::notFound();
        }
        if (! ReleaseVersion::numbered($version)) {
            throw new \InvalidArgumentException('A release\'s version is numbered.');
        }

        try {
            return $this->connections->connection()->transaction(function () use ($type, $version, $program, $by): array {
                $release = new HardwareRelease([
                    'hardware_type' => $type->value,
                    'version' => $version,
                    ...$this->keyColumns->columns($by, 'hardware_releases', 'uploaded'),
                ]);
                $release->save();
                $kept = $this->files()->keep(self::PURPOSE, $release, $program);
                if (! $kept instanceof StoredFile) {
                    // Undone whole, the record and its audit entries with it.
                    throw new ReleaseRefused($kept);
                }

                return [$release, $kept];
            });
        } catch (ReleaseRefused $refused) {
            return $refused->refusal;
        } catch (QueryException $exception) {
            if ($exception->getCode() !== self::UNIQUE_VIOLATION) {
                throw $exception;
            }

            return StandardRefusals::malformed(['releaseVersion' => 'A release of this type is on file at this version. A corrected program takes a new version.']);
        }
    }

    /**
     * Remove a release: every order that names it, then its program, then its record. A piece ordered to
     * run it is left with no order. The release's row is locked first and the pieces after it, the one
     * order of locks every change of a release and its orders takes, so an order made meanwhile waits
     * for the removal and finds the release gone; a release gone already is left as it is.
     *
     * @param  HardwareRelease  $release  The release.
     */
    public function remove(HardwareRelease $release): void
    {
        $this->connections->connection()->transaction(function () use ($release): void {
            $release = HardwareRelease::query()->whereKey($release->id)->lockForUpdate()->first();
            if ($release === null) {
                return;
            }
            foreach (Hardware::query()->where('release_id', $release->id)->orderBy('id')->lockForUpdate()->get() as $piece) {
                $piece->fill([
                    'release_id' => null,
                    'release_ordered_at' => null,
                    'release_ordered_by_person_id' => null,
                    'release_ordered_by_integration_key_id' => null,
                    'release_back_from' => null,
                    'release_fault' => null,
                ]);
                $piece->save();
            }
            $this->files()->removeAllOf(self::PURPOSE, $release);
            $release->delete();
        });
    }

    /**
     * A release's program as the stored files record it: its size and SHA-256 among it.
     *
     * @param  HardwareRelease  $release  The release.
     * @return ?StoredFile The program; null where it is gone.
     */
    public function programOf(HardwareRelease $release): ?StoredFile
    {
        return $this->files()->of(self::PURPOSE, $release)[0] ?? null;
    }

    /**
     * A release by its id, or null where there is none.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?HardwareRelease
    {
        return HardwareRelease::query()->where('public_id', $publicId)->first();
    }

    /**
     * Move who uploaded each release from the person a merge merges away to the person it keeps, through
     * the audit path.
     *
     * @param  PersonMerge  $merge  The merge under way.
     */
    public function moveReferences(PersonMerge $merge): void
    {
        foreach (HardwareRelease::query()->where('uploaded_by_person_id', $merge->from->id)->orderBy('id')->lockForUpdate()->get() as $release) {
            $release->uploaded_by_person_id = $merge->to->id;
            $release->save();
        }
    }

    /**
     * The store of files.
     */
    private function files(): StoredFiles
    {
        return ($this->files)();
    }
}
