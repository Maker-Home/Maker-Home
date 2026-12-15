<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Courses\Course;
use App\Models\Imports\ImportLink;
use App\Services\Courses\Courses;
use App\Support\Courses\CourseChange;
use App\Support\Imports\CourseNameMatch;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\InstalledPlugin;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;

/**
 * The one-off ask-reviews-of-imported-courses (docs/design.md EVT-47, MIG-6): a dry run writes nothing and
 * says what would be turned on; a write has a course the import made that does not ask for reviews ask,
 * through the ordinary change of a course, and lists one that asks already as unchanged.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class AskReviewsOfImportedCoursesTest extends ImportsTestCase
{
    /** The script's artisan name. */
    private const string COMMAND = 'mh:oneoff:ask-reviews-of-imported-courses';

    #[Group('slow')]
    public function test_an_imported_course_not_asking_is_turned_on_one_asking_is_left_and_a_dry_run_writes_nothing(): void
    {
        $source = $this->source(['readsEvents', 'readsOutlines']);
        $this->markGeneralEventTags($source, []);
        $tail = $this->tail();
        $lathe = "Lathe Basics {$tail}";
        $welding = "Welding Basics {$tail}";
        $start = CarbonImmutable::now()->utc()->addDays(5)->setTime(18, 0);
        $this->held->hold($source->name(), $this->eventRecord('ev-1', $lathe, $start), $this->eventRecord('ev-2', $welding, $start));
        $this->importFrom($source);
        $latheCourse = $this->madeCourse($source, $lathe);
        $weldingCourse = $this->madeCourse($source, $welding);
        $this->assertInstanceOf(Course::class, $this->app->make(Courses::class)->change($latheCourse, new CourseChange(null, null, null, false, null, false, null, null, classReviewsAsked: false, classReviewsAskedSent: true)));

        [$dryExit, $dryOutput] = $this->runCommand(self::COMMAND);

        $this->assertSame(0, $dryExit, $dryOutput);
        $this->assertStringContainsString('Dry run: nothing was written.', $dryOutput);
        $this->assertStringContainsString($latheCourse->public_id, $dryOutput);
        $this->assertFalse($this->asks($latheCourse), 'A dry run writes nothing.');

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertTrue($this->asks($latheCourse));
        $this->assertStringContainsString("{$welding} ({$weldingCourse->public_id}): unchanged, it asks for reviews already.", $output);
        $this->assertStringContainsString('Turned on 1, unchanged ', $output);
    }

    /**
     * The course the import made for a title.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $title  The title.
     */
    private function madeCourse(InstalledPlugin $source, string $title): Course
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Course->value)->where('source_reference', CourseNameMatch::normalized($title))->sole();

        return $this->stored(Course::class)->whereKey($link->localId())->sole();
    }

    /**
     * Whether a course asks for reviews as stored now.
     *
     * @param  Course  $course  The course.
     */
    private function asks(Course $course): bool
    {
        return (bool) $this->stored(Course::class)->whereKey($course->id)->value('class_reviews_asked');
    }

    /**
     * An event as a source holds it in full, for everyone, with one tag and one meeting of two hours.
     *
     * @param  string  $externalId  The source's id.
     * @param  string  $title  Its title.
     * @param  CarbonImmutable  $start  Its meeting's start.
     */
    private function eventRecord(string $externalId, string $title, CarbonImmutable $start): ImportedRecord
    {
        return new ImportedRecord(ImportType::Events, $externalId, [
            ImportFields::TITLE => $title,
            ImportFields::DESCRIPTION => 'What the class is about.',
            ImportFields::PLACE => 'The sample hall',
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::MEMBER_PRICE => 1500,
            ImportFields::NONMEMBER_PRICE => 2500,
            ImportFields::SEAT_LIMIT => 12,
            ImportFields::STARTS_AT => $start->format(\DateTimeInterface::ATOM),
            ImportFields::ENDS_AT => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::meetingField(0, ImportFields::STARTS_AT) => $start->format(\DateTimeInterface::ATOM),
            ImportFields::meetingField(0, ImportFields::ENDS_AT) => $start->addHours(2)->format(\DateTimeInterface::ATOM),
            ImportFields::tagField(0) => 'Class Topic',
        ]);
    }
}
