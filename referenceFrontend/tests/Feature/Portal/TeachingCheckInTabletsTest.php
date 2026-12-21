<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Middleware\RespondToModal;
use App\Services\Sessions\CheckInTabletsCard;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Hardware\TabletWords;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;

/**
 * The card "Check-in tablets" on the teaching card (docs/design.md HW-11, POR-12), with the client
 * faked: the class's tablets with Point here and "Pointed here" with Release; drawn disabled where the
 * server says the person may not point one at the class; and Point and Release redrawing the card in
 * place, each landing on the roster's address it was pressed on.
 */
final class TeachingCheckInTabletsTest extends PortalTestCase
{
    /** The class the tests open. */
    private const string CLASS_WORD = 'woodClass';

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $id = A::id(self::CLASS_WORD);
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/signatureRequests', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/registrations', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/checkIns', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id, 200, C::session(self::CLASS_WORD, 'Woodshop basics', $this->now->setTime(18, 0), [
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => true, 'maySubmitAttendance' => true, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false],
            'instructors' => [['id' => A::id('signedIn'), 'etag' => '"ra3b51e5e9ae6fff93742d7e6369dc3c1"', 'name' => 'Sample Member', 'photoUrl' => null]],
        ]));
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
    }

    public function test_the_card_draws_the_classs_tablets_with_point_here_and_release(): void
    {
        $this->api->respond('GET', self::tablets(), 200, ['items' => [
            ['etag' => '"r9a617d9ba315ebba4ba8760675aa6b9e"', 'hardwareId' => A::id('free'), 'name' => 'Front door tablet', 'pointedHere' => false, 'available' => true],
            ['etag' => '"r0a3febb6180ad15b870c99d8237e4392"', 'hardwareId' => A::id('here'), 'name' => 'Shop tablet', 'pointedHere' => true, 'available' => false],
        ]]);

        $card = InPlace::part((string) $this->get(self::classOptions())->assertOk()->getContent(), CheckInTabletsCard::PART);

        $this->assertStringContainsString(TabletWords::CARD_TITLE, $card);
        $this->assertStringContainsString('action="http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/check-in-tablets/'.A::id('free').'" data-mh-target="'.CheckInTabletsCard::PART.'"', $card);
        $this->assertStringContainsString(TabletWords::POINTED_HERE, $card);
        $this->assertStringContainsString(TabletWords::RELEASE_TITLE, $card);
    }

    public function test_where_the_server_says_the_person_may_not_point_one_the_card_draws_point_a_tablet_disabled(): void
    {
        $this->api->respond('GET', self::tablets(), 404, A::refusal('notFound', 'There is no such session.'));

        $card = InPlace::part((string) $this->get(self::classOptions())->assertOk()->getContent(), CheckInTabletsCard::PART);

        InPlace::assertDisabledIn($card, 'pointTablet', TabletWords::CANT_POINT);
        $this->assertStringNotContainsString('There is no such session.', $card);
    }

    public function test_point_here_and_release_redraw_the_card_in_place(): void
    {
        $tablet = A::id('free');
        $this->api->respond('POST', self::tablets(), 200, ['etag' => '"r22044da8c3841f0f4e02c13c172dded1"', 'hardwareId' => $tablet, 'name' => 'Front door tablet', 'pointedHere' => true, 'available' => false]);
        $this->api->respond('DELETE', self::tablets().'/'.$tablet, 204);
        $this->api->fallback('GET', self::tablets(), 200, ['items' => []]);
        $press = 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD).'/check-in-tablets/'.$tablet;

        // The tablets stand in the class's options, and each press comes back to them, so the sheet is drawn again with the tablet as it now stands.
        $this->call('PUT', $press, [], [], [], InPlace::pressed(CheckInTabletsCard::PART, self::classOptions()))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::classOptions());
        $read = (string) $this->get(self::classOptions(), InPlace::read(CheckInTabletsCard::PART))->assertOk()->getContent();
        $this->call('DELETE', $press, [], [], [], InPlace::pressed(CheckInTabletsCard::PART, self::classOptions()))->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, self::classOptions());
        $this->delete($press)->assertStatus(303)->assertRedirect(self::classOptions());

        InPlace::part($read, CheckInTabletsCard::PART);
        $this->assertStringNotContainsString('data-testid="done"', $read);
        $this->assertCount(2, $this->api->callsTo('DELETE', self::tablets().'/'.$tablet));
    }

    /**
     * The class's options, which hold the card of the tablets.
     */
    private static function classOptions(): string
    {
        return self::card().'/options';
    }

    /**
     * The roster.
     */
    private static function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD);
    }

    /**
     * The API's path of the class's tablets.
     */
    private static function tablets(): string
    {
        return '/api/v1/sessions/'.A::id(self::CLASS_WORD).'/checkInTablets';
    }
}
