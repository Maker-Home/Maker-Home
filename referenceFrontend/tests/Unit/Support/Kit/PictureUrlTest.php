<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\PictureUrl;
use PHPUnit\Framework\TestCase;

/**
 * The one rule by which a page draws a picture the API gives as the URL of its read (docs/design.md MEM-13,
 * EVT-1, SVC-1, SEC-62): the pictures' one address with the API's path and version for a page drawn for a
 * person signed in; the API's own path under the frontend's address for a visitor's page, for a program's or
 * an item's picture and nothing else; the frontend's own public address of a picture, which the
 * server hands a listing, read the same; and nothing for a URL that is no picture read.
 */
final class PictureUrlTest extends TestCase
{
    private const string PROGRAM = 'https://server.example.org/api/v1/programs/ProgramA/pictures/PictureA';

    public function test_a_signed_in_page_draws_through_the_proxy_and_a_visitors_page_at_the_public_path(): void
    {
        $this->assertSame('/photos/programs/ProgramA/pictures/PictureA', PictureUrl::of(self::PROGRAM));
        $this->assertSame('/programs/ProgramA/pictures/PictureA', PictureUrl::of(self::PROGRAM, public: true));
        $this->assertSame('/photos/items/ItemAAAA/pictures/PictureA', PictureUrl::of('https://server.example.org/api/v1/items/ItemAAAA/pictures/PictureA'));
        $this->assertSame('/programs/ProgramA/pictures/PictureA', PictureUrl::of('https://frontend.example.org/programs/ProgramA/pictures/PictureA', public: true), 'A listing\'s public address is drawn the same.');
        $this->assertSame('/photos/people/PersonAA/photo?v=0123456789abcdef', PictureUrl::of('https://server.example.org/api/v1/people/PersonAA/photo?v=0123456789abcdef'), 'A person\'s photo keeps its version.');
    }

    public function test_a_url_that_is_no_picture_read_is_drawn_nowhere(): void
    {
        $this->assertNull(PictureUrl::of('https://server.example.org/api/v1/people/PersonAA/photo?v=0123456789abcdef', public: true), 'A person\'s photo has no public address.');
        $this->assertNull(PictureUrl::of('https://server.example.org/api/v1/sessions/EventAAA'));
        $this->assertNull(PictureUrl::of('https://server.example.org/api/v1/programs/ProgramA/pictures/../calendarFeed', public: true));
        $this->assertNull(PictureUrl::of('https://server.example.org/api/v1/sessions/EventAAA/pictures/PictureA'), 'A session has no picture read of its own.');
        $this->assertNull(PictureUrl::of('https://elsewhere.example.org/photo.png'));
        $this->assertNull(PictureUrl::of(null, public: true));
    }
}
