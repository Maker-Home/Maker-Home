<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Events\EventRegistration;
use App\Jobs\Files\RemoveKeptFile;
use App\Models\Courses\Course;
use App\Models\Courses\CoursePicture;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Models\Files\StoredFile;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Courses\CoursePictures;
use App\Services\Courses\CoursePicturesTable;
use App\Services\Events\EventPictures;
use App\Services\Files\StoredFiles;
use App\Support\EventGround\EventCategoryFacts;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Events\EventsTestCase;
use Tests\Support\Files\LocalStorageInTest;

/**
 * The move of the pictures kept on classes to their courses (docs/design.md EVT-1, EVT-38): the newest
 * class's picture becomes its course's, its stored file given to the course's picture and not copied; every
 * other class's picture is removed, its file with the stored files' own job pushed to remove its bytes; a
 * course whose classes have none gets none; a general event's picture is left as it is; each change goes
 * through the audit path as the system's doing; and where no class has a picture it changes nothing. On a local disk store of files of the test's own.
 */
final class ClassPictureMoveTest extends EventsTestCase
{
    use LocalStorageInTest;

    /** The migration, by its file name. */
    private const string MIGRATION = '2026_11_19_708101_keep_a_class_picture_on_its_course.php';

    private EventCategoryFacts $category;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $this->category = $this->ground->category();
    }

    public function test_the_newest_classs_picture_becomes_its_courses_and_the_others_are_removed(): void
    {
        $facts = $this->ground->membersCourse($this->money(0), 10);
        $older = $this->classOf($facts->id, 7);
        $newer = $this->classOf($facts->id, 14);
        $bare = $this->classOf($this->ground->membersCourse($this->money(0), 10)->id, 7);
        [$olderPicture, $olderFile] = $this->keptOn($older, 3, 2);
        [$newerPicture, $newerFile] = $this->keptOn($newer, 9, 6);
        $general = $this->events->event('Open night', [$this->category], self::elsewhere(), $this->at(7), ['registration' => EventRegistration::None]);
        [$generalPicture] = $this->keptOn($general, 4, 4);
        $course = $this->stored(Course::class)->where('public_id', $facts->id)->sole();
        $removals = static fn (): int => DB::table('jobs')->where('payload', 'like', '%'.addslashes(addslashes(RemoveKeptFile::class)).'%')->count();
        $window = $this->app->make(MigrationWindow::class);
        [, $admin] = $this->admin();

        DB::beginTransaction();
        try {
            $window->during(static function (): void {
                DB::statement('DROP TABLE course_pictures');
            });
            $this->tableAsked();
            $before = $removals();
            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });
            $this->tableAsked();

            $moved = $this->stored(CoursePicture::class)->where('course_id', $course->id)->sole();
            $this->assertSame([9, 6], [$moved->width, $moved->height], 'The newest class\'s picture is the course\'s.');
            $file = $this->stored(StoredFile::class)->whereKey($newerFile->id)->sole();
            $this->assertSame([CoursePictures::PURPOSE, $moved->id, $newerFile->location, $newerFile->kept_sha256], [$file->purpose, $file->owner_id, $file->location, $file->kept_sha256], 'Its file is given to it, where it is kept, and not copied.');
            $this->assertSame(0, $this->stored(EventPicture::class)->whereKey([$olderPicture->id, $newerPicture->id])->count(), 'No class keeps a picture of its own.');
            $this->assertSame(0, $this->stored(StoredFile::class)->whereKey($olderFile->id)->count(), 'The older class\'s file is removed.');
            $this->assertSame($before + 1, $removals(), 'Its bytes are removed by the stored files\' own job.');
            $this->assertSame(0, $this->stored(CoursePicture::class)->where('course_id', $bare->course_id)->count(), 'A course whose classes have none gets none.');
            $this->assertSame(1, $this->stored(EventPicture::class)->whereKey($generalPicture->id)->count(), 'A general event\'s is left as it is.');
            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $made = array_filter($connection->heldAuditEntries(), static fn (object $entry): bool => $entry->actor->cause === 'migration:classPictureOnItsCourse');
            $this->assertGreaterThanOrEqual(4, count($made), 'Each change through the audit trail, as the system\'s doing.');
            $this->assertSame($moved->public_id, $this->callOperation('GET', '/api/v1/managedEvents/'.$older->public_id, headers: $admin)->assertStatus(200)->json('event.picture.id'), 'Every class of the course shows it.');

            $pictures = DB::table('course_pictures')->count();
            $window->during(static function (): void {
                (require database_path('migrations/'.self::MIGRATION))->up();
            });
            $this->assertSame([$pictures, $before + 1], [DB::table('course_pictures')->count(), $removals()], 'Run where no class has a picture, it changes nothing.');
        } finally {
            DB::rollBack();
            $this->tableAsked();
        }
    }

    /**
     * A class of a course, published, some days from now.
     *
     * @param  string  $courseId  The course's id.
     * @param  int  $days  How many days from now it starts.
     */
    private function classOf(string $courseId, int $days): Event
    {
        return $this->events->event('Sewing class', [$this->category], self::elsewhere(), $this->at($days), ['courseId' => $courseId, 'registration' => EventRegistration::None]);
    }

    /**
     * A picture kept on an event as the events part kept one before a class's picture was its course's: its
     * record, and its file kept by the stored files.
     *
     * @param  Event  $event  The event.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     * @return array{0: EventPicture, 1: StoredFile}
     */
    private function keptOn(Event $event, int $width, int $height): array
    {
        return DB::transaction(function () use ($event, $width, $height): array {
            $record = new EventPicture(['event_id' => $event->id, 'width' => $width, 'height' => $height]);
            $record->save();
            $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
            $file = new \SplTempFileObject;
            $file->fwrite("\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height))).$chunk('IEND', ''));
            $file->rewind();
            $kept = $this->app->make(StoredFiles::class)->keep(EventPictures::PURPOSE, $record, $file);
            $this->assertInstanceOf(StoredFile::class, $kept);

            return [$record, $kept];
        });
    }

    /**
     * Ask anew whether the table is there: a new guard, which the course's pictures are made with.
     */
    private function tableAsked(): void
    {
        $this->app->instance(CoursePicturesTable::class, new CoursePicturesTable($this->app->make(ConnectionResolverInterface::class)));
    }
}
