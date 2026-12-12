<?php

declare(strict_types=1);

namespace App\Services\HardwareReleases;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Services\Files\StoredFiles;
use App\Services\Hardware\HardwareService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\OpenedFile;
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
 * release is never changed; it can be removed, and an order that names it goes with it, unless a piece
 * states it runs it.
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
     * @param  HardwareService  $hardware  The version each piece last stated, which keeps a release it runs.
     */
    public function __construct(
        private \Closure $files,
        private ConnectionResolverInterface $connections,
        private KeyColumns $keyColumns,
        private HardwareService $hardware,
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
     *                                                                      `invalidArgument` for a version on
     *                                                                      file for the type, 0.4 and 0.4.0
     *                                                                      being one, unless it is the same
     *                                                                      version and program sent again,
     *                                                                      which is answered with the
     *                                                                      release on file; or `unavailable` when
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

            $same = $this->sameAsOnFile($type, $version, $program);

            return $same ?? StandardRefusals::invalidArgument(['releaseVersion' => 'A release of this type is on file at this version. A corrected program takes a new version.']);
        }
    }

    /**
     * The release on file for a type at a version, with its program, where it is the one sent again: the
     * same version written alike and the same program, byte for byte by its size and SHA-256. So an upload
     * sent twice, one after the other or at once, keeps one release and answers both with it, and nothing
     * is written the second time.
     *
     * @param  HardwareType  $type  The type.
     * @param  string  $version  The version as sent.
     * @param  \SplFileObject  $program  The program as sent.
     * @return ?array{0: HardwareRelease, 1: StoredFile} Null where none is on file at that version, or the one on
     *                                                   file is written otherwise or holds another program.
     *
     * @throws \RuntimeException When the program sent cannot be read.
     */
    private function sameAsOnFile(HardwareType $type, string $version, \SplFileObject $program): ?array
    {
        $release = HardwareRelease::query()->where('hardware_type', $type->value)->where('comparable_version', ReleaseVersion::comparable($version))->first();
        $kept = $release === null || $release->version !== $version ? null : $this->programOf($release);
        if ($release === null || $kept === null || $kept->sha256 === null) {
            return null;
        }
        $digest = hash_init('sha256');
        $size = 0;
        $program->rewind();
        while (! $program->eof()) {
            $part = $program->fread(65536);
            if ($part === false) {
                throw new \RuntimeException('The program sent could not be read.');
            }
            hash_update($digest, $part);
            $size += strlen($part);
        }

        return $size === $kept->size_bytes && hash_equals($kept->sha256, hash_final($digest)) ? [$release, $kept] : null;
    }

    /**
     * Remove a release: every order that names it, then its program, then its record. A piece ordered to
     * run it is left with no order. Every piece of its type is locked first, lower key first, and the
     * release after them: the one order every change of a release and its orders takes, since an order
     * locks its piece before the release ({@see HardwareReleaseOrders::order()}). So an order made meanwhile
     * is either written before the removal reads which pieces name the release, and is ended with them, or
     * waits for it and finds the release gone. A release gone already is left as it is.
     *
     * A release a piece of its type that is not retired states it runs, by the hardware's ordering of
     * versions, is kept: so one version never stands for two programs under a piece that runs it, and an
     * order that goes back from it keeps the release it goes back from on file.
     *
     * @param  HardwareRelease  $release  The release.
     * @return ?Refusal Null where it is removed or was gone; a refusal with code `stillInUse` where a piece
     *                  states it runs it, and nothing changed.
     */
    public function remove(HardwareRelease $release): ?Refusal
    {
        return $this->connections->connection()->transaction(function () use ($release): ?Refusal {
            $pieces = array_values(Hardware::query()->where('type', $release->hardware_type)->orderBy('id')->lockForUpdate()->get()->all());
            $release = HardwareRelease::query()->whereKey($release->id)->lockForUpdate()->first();
            if ($release === null) {
                return null;
            }
            if ($this->runBy($release, $pieces)) {
                return new Refusal(
                    RefusalCode::StillInUse,
                    "You can't delete a release a reader is running. Update that reader to another release first.",
                    'A piece of the release\'s type that is not retired states it runs the release\'s version.',
                );
            }
            foreach (Hardware::query()->where('release_id', $release->id)->orderBy('id')->get() as $piece) {
                $piece->fill([
                    'release_id' => null,
                    'release_ordered_at' => null,
                    'release_ordered_by_person_id' => null,
                    'release_ordered_by_integration_key_id' => null,
                    'release_back_from' => null,
                    'release_fault' => null,
                ]);
                $this->hardware->announceChange($piece);
                $piece->save();
            }
            $this->files()->removeAllOf(self::PURPOSE, $release);
            $release->delete();

            return null;
        });
    }

    /**
     * Whether any of some pieces that is not retired states it runs a release's version, by the hardware's
     * ordering.
     *
     * @param  HardwareRelease  $release  The release.
     * @param  list<Hardware>  $pieces  The pieces of its type.
     */
    private function runBy(HardwareRelease $release, array $pieces): bool
    {
        $working = array_values(array_filter($pieces, static fn (Hardware $piece): bool => $piece->retired_at === null));
        foreach ($this->hardware->getDetails($working) as $details) {
            $stated = $details->seen?->clientVersion;
            if ($stated !== null && ReleaseVersion::numbered($stated) && ReleaseVersion::compare($stated, $release->version) === 0) {
                return true;
            }
        }

        return false;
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
     * A release's program opened for reading, held to the size and SHA-256 its record keeps.
     *
     * @param  HardwareRelease  $release  The release.
     * @return OpenedFile|Refusal A refusal with code `notFound` where the program is gone, or `unavailable`
     *                            when the plugin that keeps it cannot give it now.
     */
    public function openProgram(HardwareRelease $release): OpenedFile|Refusal
    {
        $program = $this->programOf($release);

        return $program === null ? StandardRefusals::notFound() : $this->files()->open(self::PURPOSE, $release, $program->public_id);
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
