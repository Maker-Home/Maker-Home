<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\PictureAddress;
use PHPUnit\Framework\TestCase;

/**
 * The one rule by which a page draws a picture the API gives as the URL of its read (docs/design.md MEM-13,
 * EVT-1, SVC-1, SEC-62): the pictures' one address with the API's path and version for a page drawn for a
 * person signed in; the API's own path under the frontend's address for a visitor's page, for an event's, a
 * course's or an item's picture and nothing else; the frontend's own public address of a picture, which the
 * server hands a listing, read the same; and nothing for a URL that is no picture read.
 */
final class PictureAddressTest extends TestCase
{
    private const string EVENT = 'https://server.example.org/api/v1/events/EventIdOfTwentyTwoChar/pictures/PictureIdOfTwentyTwoCh';

    public function test_a_signed_in_page_draws_through_the_proxy_and_a_visitors_page_at_the_public_path(): void
    {
        $this->assertSame('/photos/events/EventIdOfTwentyTwoChar/pictures/PictureIdOfTwentyTwoCh', PictureAddress::of(self::EVENT));
        $this->assertSame('/events/EventIdOfTwentyTwoChar/pictures/PictureIdOfTwentyTwoCh', PictureAddress::of(self::EVENT, public: true));
        $this->assertSame('/courses/CourseIdOfTwentyTwoCha/pictures/PictureIdOfTwentyTwoCh', PictureAddress::of('https://server.example.org/api/v1/courses/CourseIdOfTwentyTwoCha/pictures/PictureIdOfTwentyTwoCh', public: true));
        $this->assertSame('/photos/items/ItemIdOfTwentyTwoChars/pictures/PictureIdOfTwentyTwoCh', PictureAddress::of('https://server.example.org/api/v1/items/ItemIdOfTwentyTwoChars/pictures/PictureIdOfTwentyTwoCh'));
        $this->assertSame('/events/EventIdOfTwentyTwoChar/pictures/PictureIdOfTwentyTwoCh', PictureAddress::of('https://frontend.example.org/events/EventIdOfTwentyTwoChar/pictures/PictureIdOfTwentyTwoCh', public: true), 'A listing\'s public address is drawn the same.');
        $this->assertSame('/photos/people/PersonIdOfTwentyTwoCha/photo?v=0123456789abcdef', PictureAddress::of('https://server.example.org/api/v1/people/PersonIdOfTwentyTwoCha/photo?v=0123456789abcdef'), 'A person\'s photo keeps its version.');
    }

    public function test_a_url_that_is_no_picture_read_is_drawn_nowhere(): void
    {
        $this->assertNull(PictureAddress::of('https://server.example.org/api/v1/people/PersonIdOfTwentyTwoCha/photo?v=0123456789abcdef', public: true), 'A person\'s photo has no public address.');
        $this->assertNull(PictureAddress::of('https://server.example.org/api/v1/events/EventIdOfTwentyTwoChar'));
        $this->assertNull(PictureAddress::of('https://server.example.org/api/v1/events/EventIdOfTwentyTwoChar/pictures/../calendarFeed', public: true));
        $this->assertNull(PictureAddress::of('https://elsewhere.example.org/photo.png'));
        $this->assertNull(PictureAddress::of(null, public: true));
    }
}
