<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Services\SignIn\SessionSignInStore;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\PricingLevelAnswers;

/**
 * The teaching card of a class closed to its instructor (docs/design.md EVT-11, POR-12), with the client
 * faked, for an instructor who holds no role: where the class's read says why (`teachingClosedReason`), the
 * card opens read-only with that sentence at the top and no control drawn disabled, a draft's roster refused
 * by the server drawing nothing in its place, and one past the days after it ended drawing its rows as words.
 * A refusal that names a permission does not name it to a person who holds no role.
 */
final class TeachingClosedTest extends PortalTestCase
{
    /** The class the tests open. */
    private const string CLASS_WORD = 'closedClass';

    /** Why a draft is closed, as the server says it. */
    private const string DRAFT = 'This session is a draft. Ask an admin to publish it or to take attendance.';

    /** Why one past the days after it ended is closed, as the server says it. */
    private const string PAST = 'This session ended more than 3 days ago. An admin takes its attendance now.';

    /** Now, for every test: noon of today. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->giveClassesReads();
        $id = A::id(self::CLASS_WORD);
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('signedIn').'/reimbursementRequests', 200, ['items' => [], 'nextCursor' => null, 'previousCursor' => null]);
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('program'), 404, A::refusal('notFound', 'This was not found.'));
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/instructorApplications', 200, A::list([]));
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->respond('GET', '/api/v1/tokens/current', 200, ['teaching' => true, 'rolePowersLive' => true] + A::currentToken($this->personId, $this->signInSessionId, [], 'Sample Member', 'member@example.org'));
        $this->api->respond('GET', '/api/v1/organization', 200, A::organization('UTC'));
        $this->api->respond('GET', '/api/v1/people/'.$this->personId, 200, self::personResponse($this->personId, ['memberships' => [], ...self::agreementsIncluded([])]));
        $this->api->fallback('GET', '/api/v1/people/'.$this->personId.'/sessionWaitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/walkInCodes', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/timeEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/checkIns', 200, A::list([]));
    }

    public function test_a_draft_opens_read_only_with_the_servers_sentence_and_no_control_drawn_disabled(): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->respond('GET', '/api/v1/sessions/'.$id, 200, $this->closed($this->now->modify('+3 days')->setTime(18, 0), self::DRAFT));
        $this->api->respond('GET', '/api/v1/sessions/'.$id.'/registrations', 403, A::refusal('permissionMissing', 'You do not have permission to read this roster.', permission: 'events.roster.view'));

        $page = $this->get(self::card())->assertOk();

        $page->assertSee('data-testid="cardClosed"', false)->assertSeeText(self::DRAFT);
        $page->assertDontSeeText(NoPermission::WORDS);
        $page->assertDontSee('data-testid="rosterRefused"', false)->assertDontSee('data-testid="nobodyRegistered"', false);
        $page->assertDontSee('data-testid="cardBar"', false)->assertDontSee('The permission missing is', false);
    }

    public function test_one_past_the_days_after_it_ended_opens_read_only_its_rows_as_words(): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->respond('GET', '/api/v1/sessions/'.$id, 200, $this->closed($this->now->modify('-5 days')->setTime(18, 0), self::PAST));
        $this->api->respond('GET', '/api/v1/sessions/'.$id.'/registrations', 200, A::list([self::registrant('amy', 'Amy Absent')]));

        $page = $this->get(self::card())->assertOk();

        $page->assertSeeTextInOrder([self::PAST, 'Amy Absent']);
        $page->assertDontSeeText(NoPermission::WORDS);
        $page->assertDontSee('data-testid="rosterRowCheckIn"', false)->assertDontSee('data-testid="rosterRowMore"', false)->assertDontSee('data-testid="cardBar"', false);
    }

    public function test_a_refusal_page_does_not_name_the_permission_to_a_person_who_holds_no_role(): void
    {
        $id = A::id(self::CLASS_WORD);
        $this->api->respond('GET', '/api/v1/sessions/'.$id, 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', permission: 'events.session.view'));
        $this->api->fallback('GET', '/api/v1/sessions/'.$id.'/registrations', 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', permission: 'events.roster.view'));

        $page = $this->get(self::card());

        $page->assertSeeText('You can\'t do that, or it doesn\'t exist.');
        $page->assertDontSee('data-testid="refusalPermission"', false)->assertDontSee('events.session.view', false);
    }

    /**
     * The class as its instructor who holds no role reads it, closed to them for the reason given.
     *
     * @param  \DateTimeImmutable  $starts  When it starts.
     * @param  string  $reason  Why it is closed.
     * @return array<string, mixed>
     */
    private function closed(\DateTimeImmutable $starts, string $reason): array
    {
        return ['etag' => '"r6d561c7278942078c659217badefff1f"', ...C::session(self::CLASS_WORD, 'Woodshop basics', $starts, [
            'etag' => '"rc1a104d1dc263dbd6ae2a8a8906257ca"',
            'priceFor' => 'member',
            'yours' => ['registration' => null, 'mayRegister' => false, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false],
            'instructors' => [['id' => $this->personId, 'etag' => '"rc4c254e34c9ed71a449e82a043c0f660"', 'name' => 'Sample Member', 'photoUrl' => null]],
            'teachingClosedReason' => $reason,
        ])];
    }

    /**
     * A registration as the roster lists it.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $name  The person's name.
     * @return array<string, mixed>
     */
    private static function registrant(string $word, string $name): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r342469b3caebf62a244531d55948d502"', 'person' => ['id' => A::id($word.'P'), 'etag' => '"r99fa3711dfc0e83e6a98eff172263f04"', 'name' => $name], 'state' => 'confirmed', 'toSign' => [], 'guestCount' => 0,
            'passIssuedAt' => null, 'photoUrl' => null, 'attendance' => null, 'checkedInAt' => null, 'completedAt' => null, 'notCompletedAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'earnedCertifications' => [], 'noShow' => false,
        ];
    }

    /**
     * The card's address.
     */
    private static function card(): string
    {
        return 'http://localhost/portal/teaching/'.A::id(self::CLASS_WORD);
    }
}
