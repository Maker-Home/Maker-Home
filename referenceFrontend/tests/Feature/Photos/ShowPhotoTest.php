<?php

declare(strict_types=1);

namespace Tests\Feature\Photos;

use App\Http\Controllers\Photos\ShowPhoto;
use App\Support\Kit\PictureAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The frontend's one address of the pictures the API gives as the URL of their read, `/photos/{path}`
 * (docs/design.md MEM-13, EVT-1, SVC-1, SEC-62, `photoUrl` and `picture`): one call of the read the path names, as the caller, its bytes
 * passed on inline with the type the server read from them, kept by the person's own browser for a year; not
 * found, with nothing in the answer and nothing kept, where the server says so and for a file that is no
 * picture a page draws. A path that is no picture read is never passed on.
 */
final class ShowPhotoTest extends PortalTestCase
{
    /** A picture's bytes, as the server would answer them. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsample";

    public function test_a_visitor_is_given_an_instructors_photo_with_its_type_kept_by_their_own_browser(): void
    {
        $api = '/api/v1/events/'.A::id('event').'/instructors/'.A::id('blake').'/photo';
        $this->api->respondWithFile('GET', $api, self::PICTURE, 'image/png', 'photo.png');
        $url = PictureAddress::of('https://server.example.org'.$api.'?v=3f9a1c2b7d4e5f60');
        $this->assertSame('/photos/events/'.A::id('event').'/instructors/'.A::id('blake').'/photo?v=3f9a1c2b7d4e5f60', $url, 'The page draws it from the frontend\'s address, with the API\'s path and version.');

        $response = $this->get((string) $url)->assertOk();

        $this->assertSame(self::PICTURE, $response->getContent());
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('inline', $response->headers->get('Content-Disposition'));
        $this->assertEqualsCanonicalizing(explode(', ', ShowPhoto::KEPT), explode(', ', (string) $response->headers->get('Cache-Control')));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertCount(1, $this->api->callsTo('GET', $api));
    }

    public function test_a_member_signed_in_is_given_a_persons_photo_and_not_found_where_the_server_says_so(): void
    {
        $this->signInAsMember();
        $api = '/api/v1/people/'.A::id('blake').'/photo';
        $this->api->respondWithFile('GET', $api, self::PICTURE, 'image/webp', 'photo.webp');
        $this->api->respond('GET', $api, 403, A::refusal('permissionMissing', 'You may not see this photo.'));

        $given = $this->get('/photos/people/'.A::id('blake').'/photo?v=0123456789abcdef')->assertOk();
        $this->assertSame('image/webp', $given->headers->get('Content-Type'));
        $this->assertSame(self::PICTURE, $given->getContent());
        $this->assertEqualsCanonicalizing(explode(', ', ShowPhoto::KEPT), explode(', ', (string) $given->headers->get('Cache-Control')));

        $refused = $this->get('/photos/people/'.A::id('blake').'/photo?v=0123456789abcdef')->assertNotFound();
        $this->assertSame('', $refused->getContent());
        $this->assertStringContainsString(ShowPhoto::NOT_KEPT, (string) $refused->headers->get('Cache-Control'));
        $this->assertCount(2, $this->api->callsTo('GET', $api));
    }

    public function test_a_presence_photo_is_kept_a_year_by_the_persons_own_browser_drawn_on_an_admin_page(): void
    {
        $this->signInAsMember();
        $api = '/api/v1/presencePhotos/'.A::id('presencePhoto');
        $this->api->respondWithFile('GET', $api, self::PICTURE, 'image/png', 'photo.png');

        $response = $this->withHeader('Referer', 'http://localhost/admin/presences')->get('/photos/presencePhotos/'.A::id('presencePhoto'))->assertOk();

        $this->assertEqualsCanonicalizing(explode(', ', ShowPhoto::KEPT), explode(', ', (string) $response->headers->get('Cache-Control')));
    }

    public function test_a_rosters_photo_is_kept_by_no_one(): void
    {
        $this->signInAsMember();
        $api = '/api/v1/eventRegistrations/'.A::id('registration').'/photo';
        $this->api->respondWithFile('GET', $api, self::PICTURE, 'image/png', 'photo.png');

        $response = $this->get('/photos/eventRegistrations/'.A::id('registration').'/photo?v=0123456789abcdef')->assertOk();

        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), 'The private photo is kept by no one, wherever it is drawn.');
        $this->assertFalse($response->headers->hasCacheControlDirective('max-age'));
    }

    /**
     * The path of an event's, a course's and an item's picture.
     *
     * @return array<string, array{string}>
     */
    public static function picturePaths(): array
    {
        return [
            'an event\'s' => ['events/'.A::id('event').'/pictures/'.A::id('eventPic')],
            'a course\'s' => ['courses/'.A::id('course').'/pictures/'.A::id('coursePic')],
            'an item\'s' => ['items/'.A::id('item').'/pictures/'.A::id('itemPic')],
        ];
    }

    #[DataProvider('picturePaths')]
    public function test_an_events_a_courses_and_an_items_picture_is_passed_on_with_the_callers_credentials_and_kept_a_year(string $path): void
    {
        $this->signInAsMember();
        $this->api->respondWithFile('GET', '/api/v1/'.$path, self::PICTURE, 'image/png', 'picture.png');

        $response = $this->get('/photos/'.$path)->assertOk();

        $this->assertSame(self::PICTURE, $response->getContent());
        $this->assertEqualsCanonicalizing(explode(', ', ShowPhoto::KEPT), explode(', ', (string) $response->headers->get('Cache-Control')));
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/'.$path));
    }

    public function test_a_file_that_is_no_picture_is_not_found(): void
    {
        $api = '/api/v1/eventRegistrations/'.A::id('registration').'/photo';
        $this->api->respondWithFile('GET', $api, '<svg></svg>', 'image/svg+xml', 'photo.svg');

        $this->assertSame('', $this->get('/photos/eventRegistrations/'.A::id('registration').'/photo')->assertNotFound()->getContent());
    }

    public function test_a_path_that_is_no_picture_read_is_never_passed_on_nor_drawn(): void
    {
        $this->signInAsMember();

        foreach (['/photos/people/'.A::id('blake'), '/photos/people/'.A::id('blake').'/calendarFeed', '/photos/invoices/'.A::id('invoice').'/document', '/photos/people/..%2Fhealth/photo'] as $url) {
            $this->get($url)->assertNotFound();
        }
        foreach (['/api/v1/people/'.A::id('blake'), '/api/v1/people/'.A::id('blake').'/calendarFeed', '/api/v1/invoices/'.A::id('invoice').'/document'] as $api) {
            $this->assertSame([], $this->api->callsTo('GET', $api), 'Nothing was asked of the API.');
        }
        $this->assertNull(PictureAddress::of('https://server.example.org/api/v1/people/'.A::id('blake').'/calendarFeed?secret=x'), 'An address of another read is not drawn.');
        $this->assertNull(PictureAddress::of('https://elsewhere.example.org/photo.png'));
        $this->assertNull(PictureAddress::of(null));
    }
}
