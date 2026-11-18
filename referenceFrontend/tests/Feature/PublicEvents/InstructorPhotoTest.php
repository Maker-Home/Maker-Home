<?php

declare(strict_types=1);

namespace Tests\Feature\PublicEvents;

use App\Http\Controllers\Public\Events\ShowInstructorPhoto;
use Tests\Feature\Portal\PortalTestCase;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The address of the photo an instructor of an event gave, `/events/{eventId}/instructors/{personId}/photo`
 * (docs/design.md EVT-11, MEM-13): one call, its bytes passed on with the type the server read from them,
 * as an attachment nothing keeps, to a visitor and to a person signed in alike; not found, with nothing
 * in the answer, where the server says so and for a file that is no picture a page draws.
 */
final class InstructorPhotoTest extends PortalTestCase
{
    /** A picture's bytes, as the server would answer them. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsample";

    public function test_a_visitor_is_given_the_photo_with_its_type_and_nothing_keeps_it(): void
    {
        $this->api->answerFile('GET', $this->apiPath(), self::PICTURE, 'image/png', 'photo.png');

        $answer = $this->get($this->address())->assertOk();

        $this->assertSame(self::PICTURE, $answer->getContent());
        $this->assertSame('image/png', $answer->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $answer->headers->get('Content-Disposition'));
        $this->assertSame(ShowInstructorPhoto::KEPT, $answer->headers->get('Cache-Control'));
        $this->assertCount(1, $this->api->callsTo('GET', $this->apiPath()));
    }

    public function test_a_member_signed_in_is_given_the_photo_and_not_found_where_the_server_says_so(): void
    {
        $this->signInAsMember();
        $this->api->answerFile('GET', $this->apiPath(), self::PICTURE, 'image/webp', 'photo.webp');
        $this->api->answer('GET', $this->apiPath(), 404, A::refusal('notFound', 'There is no such photo.'));

        $given = $this->get($this->address())->assertOk();
        $this->assertSame('image/webp', $given->headers->get('Content-Type'));
        $this->assertSame(self::PICTURE, $given->getContent());

        $refused = $this->get($this->address())->assertNotFound();
        $this->assertSame('', $refused->getContent());
        $this->assertCount(2, $this->api->callsTo('GET', $this->apiPath()));
    }

    public function test_a_file_that_is_no_picture_is_not_found(): void
    {
        $this->api->answerFile('GET', $this->apiPath(), '<svg></svg>', 'image/svg+xml', 'photo.svg');

        $this->assertSame('', $this->get($this->address())->assertNotFound()->getContent());
    }

    /** The frontend's address of the photo. */
    private function address(): string
    {
        return '/events/'.A::id('event').'/instructors/'.A::id('blake').'/photo';
    }

    /** The API's operation that gives it. */
    private function apiPath(): string
    {
        return '/api/v1/events/'.A::id('event').'/instructors/'.A::id('blake').'/photo';
    }
}
