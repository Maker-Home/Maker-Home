<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Events;

use App\ApiClient\PermissionKey;
use Illuminate\Http\UploadedFile;

/**
 * A class's description and picture on the event's forms: they are its course's, so no form of a class
 * asks either. In their place stand the course's picture, drawn small where it has one, and the line that
 * says so, with Open the course, drawn disabled for a person who may not change courses. The new event's
 * form swaps the picture field for the line as its course is chosen. A general event keeps its own field
 * ({@see EventPictureScreensTest}).
 */
final class ClassPictureScreensTest extends EventsScreenTestCase
{
    /** The line a class's form draws in place of its description and picture. */
    private const string LINE = 'A class\'s description and picture are its course\'s. Change them on the course.';

    /** The id of the course's picture. */
    private const string PICTURE = 'CoursePictureCoursePic';

    /**
     * The course as readCourse answers it, with its picture.
     *
     * @return array<string, mixed>
     */
    private static function pictured(): array
    {
        return ['etag' => '"r9f76e4d2257c0ab20756c533c26a38c8"', ...self::course(self::COURSE, 'Sample course'), 'picture' => ['id' => self::PICTURE, 'etag' => '"r8185df34f56a01a91133834e14358c06"', 'url' => 'https://server.example.org/api/v1/courses/'.self::COURSE.'/pictures/'.self::PICTURE, 'width' => 640, 'height' => 360]];
    }

    /**
     * Assert a class's form asks no description and no picture, and draws the course's picture and the line.
     *
     * @param  string  $html  The form's page.
     */
    private static function assertTheCoursesOwn(string $html): void
    {
        self::assertStringNotContainsString('name="picture"', $html);
        self::assertStringNotContainsString('name="removePicture"', $html);
        self::assertStringNotContainsString('name="description"', $html);
        self::assertStringContainsString(self::LINE, $html);
        self::assertStringContainsString('src="/photos/courses/'.self::COURSE.'/pictures/'.self::PICTURE.'" width="640" height="360" alt="Sample course"', $html);
    }

    public function test_a_classs_edit_form_asks_no_description_or_picture_and_draws_the_courses_with_a_link_to_edit_the_course(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 200, self::pictured());
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed([], ['picture' => ['id' => self::PICTURE, 'etag' => '"r8185df34f56a01a91133834e14358c06"', 'url' => 'https://server.example.org/api/v1/events/'.self::EVENT.'/pictures/'.self::PICTURE, 'width' => 640, 'height' => 360]]));

        $html = (string) $this->get('/admin/events/'.self::EVENT)->assertOk()->getContent();

        self::assertTheCoursesOwn($html);
        $this->assertStringContainsString('href="http://localhost/admin/courses/'.self::COURSE.'" data-testid="editClassCourse">Open the course</a>', $html);
    }

    public function test_a_class_saved_with_a_file_sends_no_picture(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit);
        $drawn = ['courseId' => self::COURSE, 'private' => '0', 'registration' => 'here', 'note' => ''];

        $this->patch('/admin/events/'.self::EVENT, ['etag' => self::EVENT_TAG, ...$drawn, 'type' => 'class', 'drawn' => $drawn, 'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\nsample")])
            ->assertRedirect('http://localhost/admin/events/'.self::EVENT);

        $this->assertSame([], $this->api->callsTo('PUT', '/api/v1/events/'.self::EVENT.'/picture'));
    }

    public function test_edit_the_course_is_drawn_disabled_for_a_person_who_may_not_change_courses(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsEventView, PermissionKey::EventsEventPublisherView);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/events/'.self::EVENT, 200, self::managed());

        self::assertControlDisabled($this->get('/admin/events/'.self::EVENT)->assertOk(), 'editClassCourse');
    }

    public function test_schedule_a_class_asks_no_description_or_picture_and_draws_the_courses(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete);
        $this->scriptChoices();
        $this->api->respond('GET', '/api/v1/courses/'.self::COURSE, 200, self::pictured());

        self::assertTheCoursesOwn((string) $this->get('/admin/events/new?course='.self::COURSE)->assertOk()->getContent());
    }

    public function test_the_new_event_form_shows_the_picture_field_for_a_general_event_and_the_line_for_each_course_chosen(): void
    {
        $this->holding(PermissionKey::EventsEventCancel, PermissionKey::EventsEventCreate, PermissionKey::EventsEventEdit, PermissionKey::EventsEventEdit, PermissionKey::EventsEventPublish, PermissionKey::EventsEventRepeat, PermissionKey::EventsEventAreaView, PermissionKey::EventsEventChangeRequestListView, PermissionKey::EventsEventPublisherEdit, PermissionKey::EventsCourseCreate, PermissionKey::EventsCourseDelete, PermissionKey::EventsCourseEdit, PermissionKey::EventsCourseInstructorCreate, PermissionKey::EventsCourseInstructorDelete);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/events/new')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="eventPictureFields" data-mh-shown-when="courseId:none"', $html);
        $this->assertStringContainsString('name="picture"', $html);
        $this->assertStringContainsString('data-testid="classPicture" data-mh-shown-when="courseId:'.self::COURSE.'"', $html);
        $this->assertStringContainsString(self::LINE, $html);
    }
}
