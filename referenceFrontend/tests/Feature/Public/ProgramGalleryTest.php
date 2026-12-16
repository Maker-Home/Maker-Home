<?php

declare(strict_types=1);

namespace Tests\Feature\Public;

use App\Support\Programs\ProgramGallery;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\ProgramAnswers;

/**
 * The card Pictures from classes on a program's page (docs/design.md POR-8, EVT-47), with the client faked: a
 * visitor's page and a member's draw the approved pictures of the program's classes' reviews as the kit's gallery,
 * a visitor's at the public address and a member's at the pictures' one address, each a link to the picture's own
 * page under the program's, opened in the modal, which draws it large with the class's name and day; the card is left out where the
 * program has none.
 */
final class ProgramGalleryTest extends PortalTestCase
{
    /** The program at the API. */
    private const string API_PROGRAM = '/api/v1/programs/las618f4';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/sessions', 200, A::list([]));
    }

    public function test_a_visitors_program_page_draws_the_gallery_and_each_picture_opens_its_own_page(): void
    {
        $this->api->fallback('GET', self::API_PROGRAM, 200, self::program([self::picture('galleryOne'), self::picture('galleryTwo')]));
        $program = A::id('laserProgram');

        $html = (string) $this->get('/programs/'.$program.'/laser-basics')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="publicProgramPictures"', $html);
        $this->assertSame(2, substr_count($html, 'data-testid="galleryPicture"'));
        $this->assertStringContainsString('href="'.url('/programs/'.$program.'/gallery/'.A::id('galleryOne')).'" data-mh-modal data-mh-page data-testid="galleryPicture"', $html);
        $this->assertStringContainsString('src="/programs/'.$program.'/sessionReviewPictures/'.A::id('galleryOne').'"', $html, 'A visitor\'s page draws it at the public address.');
        $this->assertStringContainsString('loading="lazy"', $html);
        $this->assertStringContainsString('alt="Laser basics, Thursday, January 10"', $html);
        $picture = (string) $this->get('/programs/'.$program.'/gallery/'.A::id('galleryTwo'))->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-modal-body', $picture);
        $this->assertStringContainsString('data-testid="programPictureCaption">Laser basics, Thursday, January 10</p>', $picture);
        $this->assertStringContainsString('src="/programs/'.$program.'/sessionReviewPictures/'.A::id('galleryTwo').'"', $picture);
        $this->assertStringContainsString('href="http://localhost/programs/'.$program.'/laser-basics"', $picture, 'Close leads back to the program\'s page.');
        $this->get('/programs/'.$program.'/gallery/'.A::id('notShown'))->assertNotFound();
    }

    public function test_a_members_program_page_draws_the_gallery_at_the_pictures_one_address_and_leaves_the_card_out_with_none(): void
    {
        $this->signInAsMember();
        $program = A::id('laserProgram');
        $this->api->respond('GET', self::API_PROGRAM, 200, self::program([self::picture('galleryOne')]));
        $this->api->respond('GET', self::API_PROGRAM, 200, self::program([]));

        $html = (string) $this->get('/programs/'.$program.'/laser-basics')->assertOk()->getContent();
        $bare = (string) $this->get('/programs/'.$program.'/laser-basics')->assertOk()->getContent();

        $this->assertStringContainsString('aria-label="'.ProgramGallery::TITLE.'"', $html);
        $this->assertStringContainsString('src="/photos/programs/'.$program.'/sessionReviewPictures/'.A::id('galleryOne').'"', $html);
        $this->assertStringContainsString('href="'.url('/programs/'.$program.'/gallery/'.A::id('galleryOne')).'"', $html);
        $this->assertStringNotContainsString(ProgramGallery::TITLE, $bare, 'The card is left out where the program has none.');
    }

    /**
     * The program as its read answers it, whole, with its approved review pictures.
     *
     * @param  list<array<string, mixed>>  $pictures  Its review pictures.
     * @return array<string, mixed>
     */
    private static function program(array $pictures): array
    {
        return ProgramAnswers::program('laserProgram', ['name' => 'Laser basics', 'effectiveTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => $pictures]);
    }

    /**
     * An approved picture of the program's classes' reviews, as the program's answer gives it.
     *
     * @param  string  $word  The word its id is made from.
     * @return array<string, mixed>
     */
    private static function picture(string $word): array
    {
        return [
            'id' => A::id($word), 'etag' => '"rc5d6e7f8091021324354657687980a1b"',
            'url' => 'https://server.example.org/api/v1/programs/'.A::id('laserProgram').'/sessionReviewPictures/'.A::id($word), 'width' => 1600, 'height' => 1200,
            'session' => ['id' => A::id('reviewedClass'), 'etag' => '"r2b3c4d5e6f708192a3b4c5d6e7f80910"', 'title' => 'Laser basics', 'startsAt' => '2030-01-10T23:00:00Z'],
        ];
    }
}
