<?php

declare(strict_types=1);

namespace Tests\Unit\Support\SignIn;

use App\ApiClient\OpenedSignInLink;
use App\Support\SignIn\OpenedLink;
use PHPUnit\Framework\TestCase;

/**
 * An opened link is what the API answered, reads back as it was kept, is none for a kept value of another shape or no
 * opening id, and a form is of this opening only where it carries its id.
 */
final class OpenedLinkTest extends TestCase
{
    private const string OPENING = '0Sa09f55';

    public function test_it_is_what_the_api_answered_and_reads_back_as_it_was_kept(): void
    {
        $opened = OpenedLink::of(OpenedSignInLink::fromArray([
            'type' => 'passwordReset', 'name' => 'Sample Member', 'signInAddress' => 'member@example.org',
            'replaces' => 'Another Person', 'minPasswordLength' => 15, 'suggestedPasswordLength' => 20, 'secondFactorFirst' => true,
            'address' => null, 'messagesMove' => false, 'openingId' => '0Sa09f55',
        ]));

        $this->assertEquals(new OpenedLink('passwordReset', 'Sample Member', 'member@example.org', 'Another Person', 15, 20, '0Sa09f55'), $opened);
        $this->assertFalse($opened->signsIn());
        $this->assertTrue($opened->setsPassword());
        $this->assertEquals($opened, OpenedLink::fromStored($opened->toArray()));
    }

    public function test_a_link_that_signs_nobody_in_keeps_its_address_names_nobody_and_reads_back_as_it_was_kept(): void
    {
        $opened = OpenedLink::of(OpenedSignInLink::fromArray([
            'type' => 'signInAddress', 'name' => null, 'signInAddress' => null, 'replaces' => null, 'minPasswordLength' => null,
            'suggestedPasswordLength' => null, 'secondFactorFirst' => false, 'address' => 'new@example.org', 'messagesMove' => true, 'openingId' => self::OPENING,
        ]));

        $this->assertEquals(new OpenedLink('signInAddress', null, null, null, null, null, self::OPENING, 'new@example.org', true), $opened);
        $this->assertFalse($opened->signsIn());
        $this->assertFalse($opened->setsPassword());
        $this->assertEquals($opened, OpenedLink::fromStored($opened->toArray()));
    }

    public function test_a_sign_in_link_signs_in_and_a_type_a_newer_server_sends_is_kept_as_it_came(): void
    {
        $this->assertTrue((new OpenedLink('signIn', 'Sample Member', null, null, null, null, self::OPENING))->signsIn());
        $newer = OpenedLink::of(OpenedSignInLink::fromArray([
            'type' => 'aTypeAddedLater', 'name' => 'Sample Member', 'signInAddress' => null,
            'replaces' => null, 'minPasswordLength' => null, 'suggestedPasswordLength' => null, 'secondFactorFirst' => false,
            'address' => null, 'messagesMove' => false, 'openingId' => '0Sa09f55',
        ]));

        $this->assertSame('aTypeAddedLater', $newer->type);
        $this->assertFalse($newer->signsIn());
    }

    public function test_a_kept_value_of_another_shape_is_none_and_a_field_of_the_wrong_type_is_left_out(): void
    {
        $this->assertNull(OpenedLink::fromStored([]));
        $this->assertNull(OpenedLink::fromStored(['type' => 'signIn', 'name' => 7]));
        $this->assertEquals(
            new OpenedLink('signIn', 'Sample Member', null, null, null, null, self::OPENING),
            OpenedLink::fromStored(['type' => 'signIn', 'name' => 'Sample Member', 'signInAddress' => 3, 'minPasswordLength' => '15', 'openingId' => self::OPENING]),
        );
    }

    public function test_a_kept_link_with_no_opening_id_of_its_shape_is_none(): void
    {
        foreach ([[], ['openingId' => ''], ['openingId' => 'not an id'], ['openingId' => '0123456789abcdef0123456789abcdef'], ['openingId' => substr(self::OPENING, 1)], ['openingId' => '0Sample-Opening0000000'], ['openingId' => 7]] as $opening) {
            $this->assertNull(OpenedLink::fromStored(['type' => 'signIn', 'name' => 'Sample Member', ...$opening]), (string) json_encode($opening));
        }
    }

    public function test_a_form_is_of_this_opening_only_where_it_carries_its_id(): void
    {
        $opened = new OpenedLink('signIn', 'Sample Member', null, null, null, null, self::OPENING);

        $this->assertTrue($opened->isOpening(self::OPENING));
        $this->assertFalse($opened->isOpening(''));
        $this->assertFalse($opened->isOpening('0Ot2d536'));
    }
}
