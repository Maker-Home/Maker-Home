<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Enums\Files\StoredFileType;
use App\Models\Files\StoredFile;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramPicture;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Programs\ProgramPictureRefused;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A program's picture (docs/design.md EVT-1, EVT-38, SEC-17), which every session of the program shows as its
 * own: kept, replaced, removed and given through the stored files exactly as an event's picture is, under
 * the purpose {@see PURPOSE}, whose file belongs to its {@see ProgramPicture} record, with the event's
 * picture's types and limits, these. A picture's type is decided from its
 * bytes, and its width and height are read from its own header ({@see PictureMeasure}); it is not decoded,
 * so it is kept as it was sent.
 *
 * A program has at most one. A picture set in place of another is a new record with a new id, and the
 * earlier record loses its file and then goes, in the same change, so a picture's bytes never change under
 * its id. Every change takes the program's row for update, as a change of the program does. A retired
 * program's picture is still set and removed, as a retired program is still changed. A change announces
 * `session.changed` with the field `picture` to each session of the program still shown
 * ({@see ProgramSessionChanges}).
 *
 * A picture is not personal data: its purpose names no class of a person and is not kept encrypted. Until
 * the migration that adds its table has run ({@see ProgramPicturesTable}), no program has one.
 */
final readonly class ProgramPictures
{
    /** The purpose of the stored files a picture is kept under. */
    public const string PURPOSE = 'programPicture';

    /** The most bytes of a picture. */
    public const int MAX_BYTES = 10_000_000;

    /** The widest a picture is, in pixels. */
    public const int MAX_WIDTH = 8192;

    /** The tallest a picture is, in pixels. */
    public const int MAX_HEIGHT = 8192;

    /**
     * @param  \Closure(): StoredFiles  $files  Keeps, gives and removes the pictures, made only when a file
     *                                          is asked for, so a part that takes this as it is made never
     *                                          makes the store early.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  ProgramSessionChanges  $changes  Announces the change to the program's classes.
     * @param  ProgramPicturesTable  $table  Whether the table is there yet.
     */
    public function __construct(
        private \Closure $files,
        private ConnectionResolverInterface $connections,
        private ProgramSessionChanges $changes,
        private ProgramPicturesTable $table,
    ) {}

    /**
     * The store of files.
     */
    private function files(): StoredFiles
    {
        return ($this->files)();
    }

    /**
     * The purpose a picture is kept under, which the part declares once: no person's, so no class and no
     * encryption, with the types and the largest size of an event's picture.
     */
    public static function purpose(): FilePurpose
    {
        return new FilePurpose(self::PURPOSE, ProgramPicture::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], self::MAX_BYTES, false);
    }

    /**
     * The largest picture taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files()->largestBytes(self::PURPOSE);
    }

    /**
     * Set a program's picture, in place of the one it had.
     *
     * @param  Program  $program  The program, retired or not.
     * @param  \SplFileObject  $picture  The picture, read once from its start.
     * @return array{0: ProgramPicture, 1: StoredFile}|FileRefused|Refusal The picture and its file; refused
     *                                                                     for its type, its size, its width
     *                                                                     and height, or as empty; a
     *                                                                     refusal with code `unavailable`
     *                                                                     when no storage plugin can take it
     *                                                                     now; and nothing changed, no audit
     *                                                                     entry either.
     */
    public function set(Program $program, \SplFileObject $picture): array|FileRefused|Refusal
    {
        $measured = new PictureMeasure(self::MAX_BYTES, self::MAX_WIDTH, self::MAX_HEIGHT)->of($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($program, $picture, $measured): array {
                $locked = self::lock($program);
                $earlier = $this->recordOf($locked);
                // A picture not measured is empty or too large, which the stored files refuse below.
                [$width, $height] = $measured ?? [1, 1];
                $record = new ProgramPicture(['program_id' => $locked->id, 'width' => $width, 'height' => $height]);
                $record->save();
                $kept = $this->files()->keep(self::PURPOSE, $record, $picture);
                if (! $kept instanceof StoredFile) {
                    // Undone whole, the record and its audit entries with it.
                    throw new ProgramPictureRefused($kept);
                }
                if ($earlier !== null) {
                    $this->removeRecord($earlier);
                }
                $this->changes->announce($locked, [ProgramSessionChanges::PICTURE]);

                return [$record, $kept];
            });
        } catch (ProgramPictureRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Remove a program's picture: its file, then its record.
     *
     * @param  Program  $program  The program, retired or not.
     * @return true|Refusal A refusal with code `notFound` where it has none.
     */
    public function remove(Program $program): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($program): true|Refusal {
            $locked = self::lock($program);
            $picture = $this->recordOf($locked);
            if ($picture === null) {
                return StandardRefusals::notFound();
            }
            $this->removeRecord($picture);
            $this->changes->announce($locked, [ProgramSessionChanges::PICTURE]);

            return true;
        });
    }

    /**
     * The pictures of programs, each with its file, read in two statements.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, array{0: ProgramPicture, 1: StoredFile}> By program row key; a program with none is
     *                                                             left out.
     */
    public function of(array $programKeys): array
    {
        if ($programKeys === [] || ! $this->table->isThere()) {
            return [];
        }
        $pictures = ProgramPicture::query()->whereIn('program_id', $programKeys)->get();
        $files = $pictures->isEmpty() ? [] : StoredFile::query()->where('purpose', self::PURPOSE)->whereIn('owner_id', $pictures->modelKeys())->get()->keyBy('owner_id')->all();
        $found = [];
        foreach ($pictures as $picture) {
            if (isset($files[$picture->id])) {
                $found[$picture->program_id] = [$picture, $files[$picture->id]];
            }
        }

        return $found;
    }

    /**
     * A program's picture by its id, or null where it is not the program's picture now: one replaced or
     * removed is not found, as one that never was.
     *
     * @param  int  $programKey  The program's row key.
     * @param  string  $publicId  The picture's id.
     */
    public function find(int $programKey, string $publicId): ?ProgramPicture
    {
        if (! $this->table->isThere()) {
            return null;
        }

        return ProgramPicture::query()->where('program_id', $programKey)->where('public_id', $publicId)->first();
    }

    /**
     * A picture as an answer: the file, with the stored files' own headers.
     *
     * @param  ProgramPicture  $picture  The picture.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where its file is gone;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(ProgramPicture $picture): StoredFileDownload|Refusal
    {
        $files = $this->files()->of(self::PURPOSE, $picture);
        if ($files === []) {
            return StandardRefusals::notFound();
        }

        return $this->files()->download(self::PURPOSE, $picture, $files[0]->public_id, 'picture');
    }

    /**
     * Remove a picture's file and then its record, inside the caller's transaction.
     *
     * @param  ProgramPicture  $picture  The picture.
     */
    private function removeRecord(ProgramPicture $picture): void
    {
        $this->files()->removeAllOf(self::PURPOSE, $picture);
        $picture->delete();
    }

    /**
     * A program's picture record, or null where it has none.
     *
     * @param  Program  $program  The program.
     */
    private function recordOf(Program $program): ?ProgramPicture
    {
        return ProgramPicture::query()->where('program_id', $program->id)->first();
    }

    /**
     * Take a program's row for update, so changes of its picture take turns with changes of the program.
     *
     * @param  Program  $program  The program.
     */
    private static function lock(Program $program): Program
    {
        return Program::query()->whereKey($program->id)->lockForUpdate()->firstOrFail();
    }
}
