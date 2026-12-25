<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\RespondToModal;
use App\Services\Sessions\CheckInTabletsCard;
use App\Support\Hardware\TabletWords;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The card "Check-in tablets" on the admins' page of a session, with the client faked: each tablet with its location
 * and status, Point here, "Pointed here" and Release behind its "are you sure", drawn disabled for a person who may not
 * point one, and Point and Release redrawing the card in place with a refusal in the tablet's row (HW-11).
 */
final class SessionCheckInTabletsScreensTest extends SessionsScreenTestCase
{
    /** The session's page. */
    private const string PAGE = 'http://localhost/admin/sessions/'.self::EVENT;

    /** The API's path of the session's tablets. */
    private const string TABLETS = '/api/v1/sessions/'.self::EVENT.'/checkInTablets';

    public function test_each_tablet_is_drawn_with_where_it_is_and_the_press_its_state_takes(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published']));
        $this->api->respond('GET', self::TABLETS, 200, ['items' => [
            self::tablet('free', 'Front door tablet', available: true, seen: true),
            self::tablet('here', 'Shop tablet', pointedHere: true, seen: true),
            self::tablet('busy', 'Classroom tablet'),
        ], 'nextCursor' => null, 'previousCursor' => null]);

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), CheckInTabletsCard::PART);

        $rows = self::rows($card);
        $this->assertSame(['Front door tablet', 'Shop tablet', 'Classroom tablet'], array_map(static fn (Element $row): string => trim((string) $row->querySelector('[data-testid="checkInTabletName"]')?->textContent), $rows));
        $this->assertSame('Front door · Online', trim((string) $rows[0]->querySelector('[data-testid="checkInTabletWhere"]')?->textContent));
        $this->assertNull($rows[2]->querySelector('[data-testid="checkInTabletWhere"]'), 'Where the server gives no location and status, none is drawn.');
        $point = $rows[0]->querySelector('form[data-testid="pointTabletForm"]');
        $this->assertNotNull($point);
        $this->assertSame(self::PAGE.'/check-in-tablets/'.A::id('free'), $point->getAttribute('action'));
        $this->assertSame(CheckInTabletsCard::PART, $point->getAttribute('data-mh-target'));
        $this->assertSame('PUT', $point->querySelector('input[name="_method"]')?->getAttribute('value'));
        $this->assertSame(TabletWords::POINT, trim((string) $point->querySelector('button')?->textContent));
        $this->assertSame(TabletWords::POINTED_HERE, trim((string) $rows[1]->querySelector('[data-testid="checkInTabletPointedHere"]')?->textContent));
        $release = $rows[1]->querySelector('[data-testid="releaseTablet"] form');
        $this->assertNotNull($release);
        $this->assertStringContainsString(TabletWords::RELEASE_WORDS, (string) $rows[1]->querySelector('[data-testid="releaseTablet"]')?->textContent);
        $this->assertStringContainsString(TabletWords::RELEASE_TITLE, (string) $rows[1]->querySelector('[data-testid="releaseTablet"]')?->textContent);
        $this->assertSame(CheckInTabletsCard::PART, $release->getAttribute('data-mh-target'));
        $this->assertSame(self::PAGE.'/check-in-tablets/'.A::id('here'), $release->getAttribute('action'));
        $this->assertSame(TabletWords::IN_USE, trim((string) $rows[2]->querySelector('[data-testid="checkInTabletInUse"]')?->textContent));
        $this->assertNull($rows[2]->querySelector('form'), 'A tablet in use at another class offers no press.');
    }

    public function test_no_tablet_says_none_is_set_up(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), CheckInTabletsCard::PART);

        $this->assertStringContainsString(TabletWords::NONE, $card);
    }

    public function test_a_person_who_may_not_point_a_tablet_sees_point_a_tablet_drawn_disabled_with_why(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('GET', self::TABLETS, 403, A::refusal('permissionMissing', 'You do not have permission to check people in.', permission: 'events.checkInTablet.view'));

        $card = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), CheckInTabletsCard::PART);

        InPlace::assertDisabledIn($card, 'pointTablet', TabletWords::CANT_POINT);
        $this->assertStringContainsString(TabletWords::POINT_A_TABLET, $card);
        $this->assertStringNotContainsString('<form', $card);
    }

    public function test_point_here_redraws_the_card_in_place_or_the_page_whole(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published']));
        $this->api->fallback('POST', self::TABLETS, 200, self::tablet('free', 'Front door tablet', pointedHere: true));
        $this->api->respond('GET', self::TABLETS, 200, ['items' => [self::tablet('free', 'Front door tablet', pointedHere: true)], 'nextCursor' => null, 'previousCursor' => null]);

        $this->call('PUT', self::PAGE.'/check-in-tablets/'.A::id('free'), [], [], [], InPlace::pressed(CheckInTabletsCard::PART, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $read = (string) $this->get(self::PAGE, InPlace::read(CheckInTabletsCard::PART))->assertOk()->getContent();
        $this->put(self::PAGE.'/check-in-tablets/'.A::id('free'))->assertStatus(303)->assertRedirect(self::PAGE);

        $this->assertStringContainsString(TabletWords::POINTED_HERE, InPlace::part($read, CheckInTabletsCard::PART));
        $this->assertStringNotContainsString('data-testid="done"', $read);
        $this->assertSame([['hardwareId' => A::id('free')], ['hardwareId' => A::id('free')]], array_column($this->api->callsTo('POST', self::TABLETS), 'body'), 'One call for each press.');
    }

    public function test_release_redraws_the_card_in_place_or_the_page_whole(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published']));
        $this->api->fallback('DELETE', self::TABLETS.'/'.A::id('here'), 204);
        $this->api->respond('GET', self::TABLETS, 200, ['items' => [self::tablet('here', 'Shop tablet', available: true)], 'nextCursor' => null, 'previousCursor' => null]);

        $this->call('DELETE', self::PAGE.'/check-in-tablets/'.A::id('here'), [], [], [], InPlace::pressed(CheckInTabletsCard::PART, self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::PAGE);
        $read = (string) $this->get(self::PAGE, InPlace::read(CheckInTabletsCard::PART))->assertOk()->getContent();
        $this->delete(self::PAGE.'/check-in-tablets/'.A::id('here'))->assertStatus(303)->assertRedirect(self::PAGE);

        $this->assertStringContainsString(TabletWords::POINT, InPlace::part($read, CheckInTabletsCard::PART));
        $this->assertStringNotContainsString('data-testid="done"', $read);
        $this->assertCount(2, $this->api->callsTo('DELETE', self::TABLETS.'/'.A::id('here')));
    }

    public function test_a_refused_point_is_drawn_in_the_tablets_row_in_the_servers_words(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionRepeat, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit);
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published']));
        $this->api->respond('POST', self::TABLETS, 409, A::refusal('takenByAnother', 'Another class took this tablet a moment ago.'));
        $this->api->respond('GET', self::TABLETS, 200, ['items' => [self::tablet('free', 'Front door tablet', available: true)], 'nextCursor' => null, 'previousCursor' => null]);

        $this->call('PUT', self::PAGE.'/check-in-tablets/'.A::id('free'), [], [], [], InPlace::pressed(CheckInTabletsCard::PART, self::PAGE))->assertRedirect(self::PAGE);
        $card = InPlace::part((string) $this->get(self::PAGE, InPlace::read(CheckInTabletsCard::PART))->assertOk()->getContent(), CheckInTabletsCard::PART);

        $this->assertStringContainsString('Another class took this tablet a moment ago.', (string) self::rows($card)[0]->querySelector('[data-testid="checkInTabletRefused"]')?->textContent);
    }

    /**
     * A tablet as listing the class's tablets answers it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  Its name.
     * @param  bool  $pointedHere  Whether it is pointed at this class.
     * @param  bool  $available  Whether it is idle.
     * @param  bool  $seen  Whether the caller may see hardware, and so is given its location and status.
     * @return array<string, mixed>
     */
    private static function tablet(string $word, string $name, bool $pointedHere = false, bool $available = false, bool $seen = false): array
    {
        $tablet = ['etag' => '"r59811f65666ed6d3da9ff04e3d33c14f"', 'hardwareId' => A::id($word), 'name' => $name, 'pointedHere' => $pointedHere, 'available' => $available];

        return $seen ? $tablet + ['etag' => '"rcbe4df637bf49a72c2a18cf1a9370605"', 'location' => ['type' => 'area', 'id' => A::id('frontDoor'), 'etag' => '"r9693ffd338f86e08862103ba2bf49cae"', 'name' => 'Front door'], 'status' => 'online'] : $tablet;
    }

    /**
     * The rows of the card.
     *
     * @param  string  $card  The card, as the page draws it.
     * @return list<Element>
     */
    private static function rows(string $card): array
    {
        return array_values(iterator_to_array(HTMLDocument::createFromString('<!doctype html><body>'.$card, LIBXML_NOERROR)->querySelectorAll('[data-testid="checkInTablet"]')));
    }
}
