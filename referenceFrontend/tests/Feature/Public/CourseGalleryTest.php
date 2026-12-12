<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Support\Classes\CourseGallery;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CourseAnswers;

/**
 * The card Pictures from classes on a course's page (docs/design.md POR-8, EVT-47), with the client faked: a
 * visitor's page and a member's draw the approved pictures of the course's classes' reviews as the kit's gallery,
 * a visitor's at the public address and a member's at the pictures' one address, each a link to the picture's own
 * page, opened in the modal, which draws it large with the class's name and day; the card is left out where the
 * course has none.
 */
final class CourseGalleryTest extends PortalTestCase
{
    /** The course at the API. */
    private const string API_COURSE = '/api/v1/courses/laserCoursexxxxxxxxxxx';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/events', 200, A::list([]));
    }

    public function test_a_visitors_course_page_draws_the_gallery_and_each_picture_opens_its_own_page(): void
    {
        $this->api->fallback('GET', self::API_COURSE, 200, self::course([self::picture('galleryOne'), self::picture('galleryTwo')]));
        $course = A::id('laserCourse');

        $html = (string) $this->get('/courses/'.$course)->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="publicCoursePictures"', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="galleryPicture"'));
        $this->assertStringContainsString('href="'.url('/classes/'.$course.'/pictures/'.A::id('galleryOne')).'" data-mh-modal data-mh-page data-testid="galleryPicture"', $html);
        $this->assertStringContainsString('src="/courses/'.$course.'/classReviewPictures/'.A::id('galleryOne').'"', $html, 'A visitor\'s page draws it at the public address.');
        $this->assertStringContainsString('loading="lazy"', $html);
        $this->assertStringContainsString('alt="Laser basics, Thursday, January 10"', $html);
        $picture = (string) $this->get('/classes/'.$course.'/pictures/'.A::id('galleryTwo'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-modal-body', $picture);
        $this->assertStringContainsString('data-testid="coursePictureCaption">Laser basics, Thursday, January 10</p>', $picture);
        $this->assertStringContainsString('src="/courses/'.$course.'/classReviewPictures/'.A::id('galleryTwo').'"', $picture);
        $this->get('/classes/'.$course.'/pictures/'.A::id('notShown'))->assertNotFound();
    }

    public function test_a_members_course_page_draws_the_gallery_at_the_pictures_one_address_and_leaves_the_card_out_with_none(): void
    {
        $this->signInAsMember();
        $course = A::id('laserCourse');
        $this->api->respond('GET', self::API_COURSE, 200, self::course([self::picture('galleryOne')]));
        $this->api->respond('GET', self::API_COURSE, 200, self::course([]));

        $html = (string) $this->get('/portal/classes/'.$course)->assertOk()->getContent();
        $bare = (string) $this->get('/portal/classes/'.$course)->assertOk()->getContent();

        $this->assertStringContainsString('aria-label="'.CourseGallery::TITLE.'"', $html);
        $this->assertStringContainsString('src="/photos/courses/'.$course.'/classReviewPictures/'.A::id('galleryOne').'"', $html);
        $this->assertStringContainsString('href="'.url('/portal/classes/'.$course.'/pictures/'.A::id('galleryOne')).'"', $html);
        $this->assertStringNotContainsString(CourseGallery::TITLE, $bare, 'The card is left out where the course has none.');
    }

    /**
     * The course as its read answers it, whole, with its approved review pictures.
     *
     * @param  list<array<string, mixed>>  $pictures  Its review pictures.
     * @return array<string, mixed>
     */
    private static function course(array $pictures): array
    {
        return CourseAnswers::course('laserCourse', ['name' => 'Laser basics', 'classReviewPictures' => $pictures]);
    }

    /**
     * An approved picture of the course's classes' reviews, as the course's answer gives it.
     *
     * @param  string  $word  The word its id is made from.
     * @return array<string, mixed>
     */
    private static function picture(string $word): array
    {
        return [
            'id' => A::id($word), 'etag' => '"rc5d6e7f8091021324354657687980a1b"',
            'url' => 'https://server.example.org/api/v1/courses/'.A::id('laserCourse').'/classReviewPictures/'.A::id($word), 'width' => 1600, 'height' => 1200,
            'event' => ['id' => A::id('reviewedClass'), 'etag' => '"r2b3c4d5e6f708192a3b4c5d6e7f80910"', 'title' => 'Laser basics', 'startsAt' => '2030-01-10T23:00:00Z'],
        ];
    }
}
