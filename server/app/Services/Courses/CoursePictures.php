<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Enums\Files\StoredFileType;
use App\Models\Courses\Course;
use App\Models\Courses\CoursePicture;
use App\Models\Files\StoredFile;
use App\Services\Events\EventPictures;
use App\Services\Files\StoredFiles;
use App\Support\Api\StandardRefusals;
use App\Support\Courses\CoursePictureRefused;
use App\Support\Files\FilePurpose;
use App\Support\Files\FileRefused;
use App\Support\Files\PictureMeasure;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A course's picture (docs/design.md EVT-1, EVT-38, SEC-17), which every class of the course shows as its
 * own: kept, replaced, removed and given through the stored files exactly as an event's picture is, under
 * the purpose {@see PURPOSE}, whose file belongs to its {@see CoursePicture} record, with the event's
 * picture's types and limits, read from there ({@see EventPictures}). A picture's type is decided from its
 * bytes, and its width and height are read from its own header ({@see PictureMeasure}); it is not decoded,
 * so it is kept as it was sent.
 *
 * A course has at most one. A picture set in place of another is a new record with a new id, and the
 * earlier record loses its file and then goes, in the same change, so a picture's bytes never change under
 * its id. Every change takes the course's row for update, as a change of the course does. A retired
 * course's picture is still set and removed, as a retired course is still changed. A change announces
 * `event.changed` with the field `picture` to each class of the course still shown
 * ({@see CourseClassChanges}).
 *
 * A picture is not personal data: its purpose names no class of a person and is not kept encrypted. Until
 * the migration that adds its table has run ({@see CoursePicturesTable}), no course has one.
 */
final readonly class CoursePictures
{
    /** The purpose of the stored files a picture is kept under. */
    public const string PURPOSE = 'coursePicture';

    /**
     * @param  \Closure(): StoredFiles  $files  Keeps, gives and removes the pictures, made only when a file
     *                                          is asked for, so a part that takes this as it is made never
     *                                          makes the store early.
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CourseClassChanges  $changes  Announces the change to the course's classes.
     * @param  CoursePicturesTable  $table  Whether the table is there yet.
     */
    public function __construct(
        private \Closure $files,
        private ConnectionResolverInterface $connections,
        private CourseClassChanges $changes,
        private CoursePicturesTable $table,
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
        return new FilePurpose(self::PURPOSE, CoursePicture::class, [StoredFileType::Png, StoredFileType::Jpeg, StoredFileType::Webp], EventPictures::MAX_BYTES, false);
    }

    /**
     * The largest picture taken, in bytes: what an operation reads of a body, and no more.
     */
    public function largestBytes(): int
    {
        return $this->files()->largestBytes(self::PURPOSE);
    }

    /**
     * Set a course's picture, in place of the one it had.
     *
     * @param  Course  $course  The course, retired or not.
     * @param  \SplFileObject  $picture  The picture, read once from its start.
     * @return array{0: CoursePicture, 1: StoredFile}|FileRefused|Refusal The picture and its file; refused
     *                                                                    for its type, its size, its width
     *                                                                    and height, or as empty; a
     *                                                                    refusal with code `unavailable`
     *                                                                    when no storage plugin can take it
     *                                                                    now; and nothing changed, no audit
     *                                                                    entry either.
     */
    public function set(Course $course, \SplFileObject $picture): array|FileRefused|Refusal
    {
        $measured = new PictureMeasure(EventPictures::MAX_BYTES, EventPictures::MAX_WIDTH, EventPictures::MAX_HEIGHT)->of($picture);
        if ($measured instanceof FileRefused) {
            return $measured;
        }

        try {
            return $this->connections->connection()->transaction(function () use ($course, $picture, $measured): array {
                $locked = self::lock($course);
                $earlier = $this->recordOf($locked);
                // A picture not measured is empty or too large, which the stored files refuse below.
                [$width, $height] = $measured ?? [1, 1];
                $record = new CoursePicture(['course_id' => $locked->id, 'width' => $width, 'height' => $height]);
                $record->save();
                $kept = $this->files()->keep(self::PURPOSE, $record, $picture);
                if (! $kept instanceof StoredFile) {
                    // Undone whole, the record and its audit entries with it.
                    throw new CoursePictureRefused($kept);
                }
                if ($earlier !== null) {
                    $this->removeRecord($earlier);
                }
                $this->changes->announce($locked, [CourseClassChanges::PICTURE]);

                return [$record, $kept];
            });
        } catch (CoursePictureRefused $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Remove a course's picture: its file, then its record.
     *
     * @param  Course  $course  The course, retired or not.
     * @return true|Refusal A refusal with code `notFound` where it has none.
     */
    public function remove(Course $course): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($course): true|Refusal {
            $locked = self::lock($course);
            $picture = $this->recordOf($locked);
            if ($picture === null) {
                return StandardRefusals::notFound();
            }
            $this->removeRecord($picture);
            $this->changes->announce($locked, [CourseClassChanges::PICTURE]);

            return true;
        });
    }

    /**
     * The pictures of courses, each with its file, read in two statements.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, array{0: CoursePicture, 1: StoredFile}> By course row key; a course with none is
     *                                                            left out.
     */
    public function of(array $courseKeys): array
    {
        if ($courseKeys === [] || ! $this->table->isThere()) {
            return [];
        }
        $pictures = CoursePicture::query()->whereIn('course_id', $courseKeys)->get();
        $files = $pictures->isEmpty() ? [] : StoredFile::query()->where('purpose', self::PURPOSE)->whereIn('owner_id', $pictures->modelKeys())->get()->keyBy('owner_id')->all();
        $found = [];
        foreach ($pictures as $picture) {
            if (isset($files[$picture->id])) {
                $found[$picture->course_id] = [$picture, $files[$picture->id]];
            }
        }

        return $found;
    }

    /**
     * A course's picture by its id, or null where it is not the course's picture now: one replaced or
     * removed is not found, as one that never was.
     *
     * @param  int  $courseKey  The course's row key.
     * @param  string  $publicId  The picture's id.
     */
    public function find(int $courseKey, string $publicId): ?CoursePicture
    {
        if (! $this->table->isThere()) {
            return null;
        }

        return CoursePicture::query()->where('course_id', $courseKey)->where('public_id', $publicId)->first();
    }

    /**
     * A picture as an answer: the file, with the stored files' own headers.
     *
     * @param  CoursePicture  $picture  The picture.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where its file is gone;
     *                                    `unavailable` when the plugin that keeps it cannot give it now.
     */
    public function download(CoursePicture $picture): StoredFileDownload|Refusal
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
     * @param  CoursePicture  $picture  The picture.
     */
    private function removeRecord(CoursePicture $picture): void
    {
        $this->files()->removeAllOf(self::PURPOSE, $picture);
        $picture->delete();
    }

    /**
     * A course's picture record, or null where it has none.
     *
     * @param  Course  $course  The course.
     */
    private function recordOf(Course $course): ?CoursePicture
    {
        return CoursePicture::query()->where('course_id', $course->id)->first();
    }

    /**
     * Take a course's row for update, so changes of its picture take turns with changes of the course.
     *
     * @param  Course  $course  The course.
     */
    private static function lock(Course $course): Course
    {
        return Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
    }
}
