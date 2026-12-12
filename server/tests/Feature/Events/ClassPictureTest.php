<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Http\Requests\Events\SetEventPictureRequest;
use App\Models\Courses\Course;
use App\Models\Courses\CoursePicture;
use App\Models\Events\Event;
use App\Models\Events\EventPicture;
use App\Models\Files\StoredFile;
use App\Services\Courses\CoursePictures;
use App\Services\Events\EventPictures;
use App\Support\Events\EventCategoryDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Files\LocalStorageInTest;

/**
 * A class's picture is its course's (docs/design.md EVT-1, EVT-38, P6): every answer of a class that
 * carries a picture carries its course's, under the course picture's id, read through its course at each
 * answer, with no statement more for a longer list; the class's own addresses give it to exactly those who
 * read the class whole and to the admins who read every event; anyone reads it at the course's address
 * while the course is offered (POR-8), and an earlier id is not found. A class has no picture of its own: setting or removing
 * one is refused, a repeat of a class and a class started from another copy none, and a draft given a
 * course loses its own. On a local disk store of files of the test's own.
 */
final class ClassPictureTest extends EventsTestCase
{
    use LocalStorageInTest;

    private EventCategoryDetails $category;

    /** @var array<string, string> */
    private array $admin;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalStorageRoot();
        $this->placeLocalStorage();
        $this->category = $this->ground->category();
        [, $this->admin] = $this->admin();
    }

    /**
     * Call an operation with a body that is not JSON, forgetting the picture's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  string  $body  The body as it is sent.
     * @param  string  $contentType  What it is said to be.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperationWithBody(string $method, string $uri, string $body, string $contentType, array $headers = []): TestResponse
    {
        Once::flush();
        $response = parent::callOperationWithBody($method, $uri, $body, $contentType, $headers);
        $this->app->forgetInstance(SetEventPictureRequest::class);

        return $response;
    }

    public function test_every_answer_of_a_class_carries_its_courses_picture(): void
    {
        $course = $this->courseFor();
        $class = $this->classOf($course);
        $bytes = self::png(12, 8);
        $picture = $this->pictureOf($course, $bytes);
        $api = rtrim((string) config('app.url'), '/').'/api/v1';
        $answer = ['id' => $picture->public_id, 'url' => $api.'/events/'.$class->public_id.'/pictures/'.$picture->public_id, 'width' => 12, 'height' => 8];

        $this->assertSame($answer, $this->withoutTags($this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)->json('picture')), 'The class\'s page.');
        $listed = array_values(array_filter((array) $this->callOperation('GET', '/api/v1/events?'.$this->span($this->category->id))->assertStatus(200)->json('items'), static fn (array $item): bool => $item['id'] === $class->public_id));
        $this->assertSame($answer, $this->withoutTags($listed[0]['picture']), 'The calendar.');
        $this->assertSame($answer, $this->withoutTags($this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $this->admin)->assertStatus(200)->json('picture')), 'The admin\'s read.');
        [, $reader] = $this->signedIn([Permission::EventsCourseView]);
        $this->assertSame([...$answer, 'url' => $api.'/courses/'.$course->public_id.'/pictures/'.$picture->public_id], $this->withoutTags($this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $reader)->assertStatus(200)->json('picture')), 'The course, at its own address.');
        $this->assertSame(0, $this->stored(EventPicture::class)->where('event_id', $class->id)->count(), 'Nothing is kept on the class.');

        $this->app->make(CoursePictures::class)->remove($course);
        $this->callOperation('GET', '/api/v1/events/'.$class->public_id)->assertStatus(200)->assertJsonMissingPath('picture');
    }

    public function test_a_list_of_classes_reads_their_courses_pictures_with_no_statement_more(): void
    {
        $one = $this->courseFor();
        $this->classOf($one);
        $this->pictureOf($one, self::png(2, 2));
        $general = $this->events->event('Open night', [$this->category], self::elsewhere(), $this->at(9), ['registration' => EventRegistration::None]);
        $this->callOperationWithBody('PUT', '/api/v1/events/'.$general->public_id.'/picture', self::png(4, 4), 'image/png', $this->withTagOfWritten('PUT', '/api/v1/events/'.$general->public_id.'/picture', null, $this->admin))->assertStatus(200);
        $few = $this->pictureStatements();
        foreach ([1, 2, 3] as $more) {
            $course = $this->courseFor();
            $this->classOf($course, $more + 7);
            $this->pictureOf($course, self::png(3, 3));
        }

        $many = $this->pictureStatements();

        $this->assertSame([2, 5], [$few[0], $many[0]], 'Every event of the list is given its picture.');
        $this->assertSame($few[1], $many[1], 'The same statements, however many classes and courses.');
    }

    public function test_the_classs_address_gives_its_courses_picture_to_whoever_reads_the_class_whole(): void
    {
        $course = $this->courseFor();
        $class = $this->classOf($course);
        $draft = $this->classOf($course, 9, publish: false);
        $bytes = self::png(5, 5).random_bytes(64);
        $earlier = $this->pictureOf($course, self::png(2, 2));
        $picture = $this->pictureOf($course, $bytes);
        $other = $this->courseFor();
        $otherPicture = $this->pictureOf($other, self::png(2, 2));

        $this->assertSame($bytes, $this->readAsVisitor($class, $picture->public_id)->assertStatus(200)->streamedContent(), 'A visitor reads it at the class\'s address.');
        $this->readAsVisitor($class, $earlier->public_id)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->readAsVisitor($class, $otherPicture->public_id)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->readAsVisitor($draft, $picture->public_id)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($bytes, $this->callOperation('GET', '/api/v1/events/'.$draft->public_id.'/pictures/'.$picture->public_id, headers: $this->admin)->assertStatus(200)->streamedContent(), 'The admins who read every event read a draft\'s.');
    }

    public function test_anyone_reads_the_picture_of_a_course_offered_and_an_earlier_id_is_not_found(): void
    {
        $course = $this->courseFor(EventAudience::Members);
        $earlier = $this->pictureOf($course, self::png(2, 2));
        $bytes = self::png(7, 3);
        $picture = $this->pictureOf($course, $bytes);
        $member = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $member);
        [, $asMember] = $this->signedIn(person: $member);
        [, $nonmember] = $this->signedIn();

        $file = $this->callOperation('GET', $this->coursePath($course, $picture->public_id), headers: $asMember)->assertStatus(200);
        $this->assertSame($bytes, $file->streamedContent());
        $this->assertSame('image/png', $file->headers->get('Content-Type'));
        $this->callOperation('GET', $this->coursePath($course, $earlier->public_id), headers: $asMember)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        // A course's picture is given to anyone while it is not retired, as the list of courses shows a visitor every course by its picture (POR-8).
        $this->assertSame($bytes, $this->callOperation('GET', $this->coursePath($course, $picture->public_id), headers: $nonmember)->assertStatus(200)->streamedContent());
        $this->assertSame($bytes, $this->callOperation('GET', $this->coursePath($course, $picture->public_id))->assertStatus(200)->streamedContent());
    }

    public function test_a_classs_own_picture_is_refused_to_everyone_and_a_general_events_is_set(): void
    {
        $course = $this->courseFor();
        $class = $this->classOf($course);
        $general = $this->events->event('Open night', [$this->category], self::elsewhere(), $this->at(7), ['registration' => EventRegistration::None]);
        $words = "A class's picture is its course's. Change it on the course.";

        $this->callOperationWithBody('PUT', '/api/v1/events/'.$class->public_id.'/picture', self::png(2, 2), 'image/png', $this->withTagOfWritten('PUT', '/api/v1/events/'.$class->public_id.'/picture', null, $this->admin))->assertStatus(422)
            ->assertJsonPath('error.code', 'setOnTheCourse')->assertJsonPath('error.message', $words)->assertJsonPath('error.fields.picture', $words);
        $this->callOperationFromRead('DELETE', '/api/v1/events/'.$class->public_id.'/picture', headers: $this->admin)->assertStatus(422)->assertJsonPath('error.code', 'setOnTheCourse');
        $this->callOperationWithBody('PUT', '/api/v1/events/'.$general->public_id.'/picture', self::png(2, 2), 'image/png', $this->withTagOfWritten('PUT', '/api/v1/events/'.$general->public_id.'/picture', null, $this->admin))->assertStatus(200);
        $this->assertSame(0, $this->stored(EventPicture::class)->where('event_id', $class->id)->count());
    }

    public function test_a_repeat_of_a_class_and_a_class_started_from_another_copy_no_picture(): void
    {
        $course = $this->courseFor();
        $class = $this->classOf($course);
        $picture = $this->pictureOf($course, self::png(4, 4));
        $general = $this->events->event('Open night', [$this->category], self::elsewhere(), $this->at(7), ['registration' => EventRegistration::None]);
        $this->callOperationWithBody('PUT', '/api/v1/events/'.$general->public_id.'/picture', self::png(2, 2), 'image/png', $this->withTagOfWritten('PUT', '/api/v1/events/'.$general->public_id.'/picture', null, $this->admin))->assertStatus(200);
        $before = $this->stored(EventPicture::class)->count();

        $repeats = (array) $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$this->admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $fromClass = $this->startedFrom($class, null);
        $fromGeneral = $this->startedFrom($general, $course);

        $this->assertSame($before, $this->stored(EventPicture::class)->count(), 'No class is given a picture of its own.');
        foreach ([$repeats[0], $repeats[1], $fromClass, $fromGeneral] as $made) {
            $this->assertSame($picture->public_id, $made['picture']['id'], 'Each shows its course\'s.');
        }
    }

    public function test_a_draft_given_a_course_loses_its_own_picture(): void
    {
        $course = $this->courseFor();
        $draft = $this->events->event('Sewing night', [$this->category], self::elsewhere(), $this->at(7), ['registration' => EventRegistration::None], publish: false);
        $own = $this->callOperationWithBody('PUT', '/api/v1/events/'.$draft->public_id.'/picture', self::png(2, 2), 'image/png', $this->withTagOfWritten('PUT', '/api/v1/events/'.$draft->public_id.'/picture', null, $this->admin))->assertStatus(200)->json('picture.id');
        $record = $this->stored(EventPicture::class)->where('public_id', $own)->sole();
        $picture = $this->pictureOf($course, self::png(3, 3));

        $this->callOperationFromRead('PATCH', '/api/v1/events/'.$draft->public_id, ['courseId' => $course->public_id], $this->admin)->assertStatus(200)->assertJsonPath('picture.id', $picture->public_id);

        $this->assertSame(0, $this->stored(EventPicture::class)->whereKey($record->id)->count(), 'Its record is gone.');
        $this->assertSame(0, $this->stored(StoredFile::class)->where('purpose', EventPictures::PURPOSE)->where('owner_id', $record->id)->count(), 'Its file is gone.');
    }

    /**
     * A course, its record, and who its classes are for.
     *
     * @param  EventAudience  $audience  Who it is for.
     */
    private function courseFor(EventAudience $audience = EventAudience::Everyone): Course
    {
        $details = $this->ground->membersCourse($this->money(0), 10);
        $course = $this->stored(Course::class)->where('public_id', $details->id)->sole();
        // A class made of it gives the course who it is for, as the events fixture makes one.
        $course->audience = $audience;

        return $course;
    }

    /**
     * A class of a course, registered for nowhere, some days from now, published unless asked not to be.
     *
     * @param  Course  $course  The course.
     * @param  int  $days  How many days from now it starts.
     * @param  bool  $publish  Whether it is published.
     */
    private function classOf(Course $course, int $days = 7, bool $publish = true): Event
    {
        return $this->events->event('Sewing class', [$this->category], self::elsewhere(), $this->at($days), ['courseId' => $course->public_id, 'audience' => $course->audience, 'registration' => EventRegistration::None], publish: $publish);
    }

    /**
     * Give a course a picture, as the courses part sets it.
     *
     * @param  Course  $course  The course.
     * @param  string  $bytes  The picture.
     */
    private function pictureOf(Course $course, string $bytes): CoursePicture
    {
        $file = new \SplTempFileObject;
        $file->fwrite($bytes);
        $file->rewind();
        $set = $this->app->make(CoursePictures::class)->set($course, $file);
        $this->assertIsArray($set);

        return $set[0];
    }

    /**
     * An event started from another, a week later, as a class of a course where one is given.
     *
     * @param  Event  $from  The event it starts from.
     * @param  ?Course  $course  Its course; null for the other event's.
     * @return array<string, mixed> The event as its answer gives it.
     */
    private function startedFrom(Event $from, ?Course $course): array
    {
        $body = ['fromEventId' => $from->public_id, 'meetings' => [['startsAt' => self::iso($this->at(30)), 'endsAt' => self::iso($this->at(30, 20))]], ...($course === null ? [] : ['courseId' => $course->public_id])];

        return (array) $this->callOperationFromRead('POST', '/api/v1/events', $body, [...$this->admin, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201)->json();
    }

    /**
     * Read an event's picture from the calendar, as a visitor.
     *
     * @param  Event  $event  The event.
     * @param  string  $id  The picture's id.
     * @return TestResponse<Response>
     */
    private function readAsVisitor(Event $event, string $id): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/pictures/'.$id);
    }

    /**
     * The address of a course's picture.
     *
     * @param  Course  $course  The course.
     * @param  string  $id  The picture's id.
     */
    private function coursePath(Course $course, string $id): string
    {
        return '/api/v1/courses/'.$course->public_id.'/pictures/'.$id;
    }

    /**
     * The admins' list of this test's events read once: how many of its items carry a picture, and how many statements
     * read the pictures.
     *
     * @return array{0: int, 1: int}
     */
    private function pictureStatements(): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $items = (array) $this->callOperation('GET', '/api/v1/events?state=draft,published,private,canceled&limit=200&categoryId='.$this->category->id, headers: $this->admin)->assertStatus(200)->json('items');
            // Whether each table is there is asked once, and is no read of the pictures.
            $statements = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => (str_contains((string) $query['query'], '_pictures') && ! str_contains((string) $query['query'], 'pg_class')) || (str_contains((string) $query['query'], 'stored_files') && array_intersect([CoursePictures::PURPOSE, EventPictures::PURPOSE], $query['bindings']) !== [])));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return [count(array_filter($items, static fn (array $item): bool => isset($item['picture']))), $statements];
    }

    /**
     * A PNG picture of a width and height: its signature, its header, its pixels and its end.
     *
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    private static function png(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1A\n".$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0)).$chunk('IDAT', (string) gzcompress(str_repeat("\0".str_repeat("\xFF\x80\x00", $width), $height))).$chunk('IEND', '');
    }
}
