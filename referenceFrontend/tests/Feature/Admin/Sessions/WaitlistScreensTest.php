<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Support\Admin\Sessions\SessionWords;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The card "Waiting list" on the admins' page of a session (docs/design.md EVT-31,
 * `listSessionWaitlistEntries`), drawn where the session has a waiting list, for an admin the API says may see
 * every registration: which way it works, then each person waiting in order, by name or by the address of
 * a place made without signing in, with since when and whether a seat is offered and until when; with
 * nobody, "Nobody is waiting."
 */
final class WaitlistScreensTest extends SessionsScreenTestCase
{
    public function test_the_card_lists_each_person_waiting_in_order_with_the_seat_offered_and_until_when(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsRosterView, PermissionKey::EventsSessionWaitlistEntryView, PermissionKey::MembersPersonView);
        $this->scriptPage(['waitlistMode' => 'inTurn']);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/waitlistEntries', 200, A::list([
            self::entry('first', 'offered', 1, A::personSummary('firstPerson', 'First Person'), offerEnds: self::at('+20 minutes')),
            self::entry('second', 'waiting', 2, null, 'second@example.org'),
            self::entry('gone', 'left', null, A::personSummary('gonePerson', 'Gone Person')),
        ]));

        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSeeInOrder(['Who is registered', 'Waiting list', SessionWords::waitlistMode('inTurn'), 'Position', 'Person', 'Since', 'Seat offered',
            '1', 'First Person', 'Until', self::shown(self::at('+20 minutes')), '2', 'second@example.org', 'No', 'Seats being held']);
        $page->assertDontSee('Gone Person');
        $page->assertSee('href="http://localhost/admin/people/'.A::id('firstPerson').'"', false);
    }

    public function test_with_nobody_waiting_the_card_says_so(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionPurchaseView, PermissionKey::EventsRegistrationView, PermissionKey::EventsRosterView, PermissionKey::EventsSessionWaitlistEntryView);
        $this->scriptPage(['waitlistMode' => 'everyone']);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/waitlistEntries', 200, A::list([]));

        $this->get('/admin/sessions/'.self::EVENT)->assertOk()
            ->assertSeeInOrder(['Waiting list', SessionWords::waitlistMode('everyone'), 'Nobody is waiting.']);
    }

    /**
     * Script the session's page: a published session with a limit of seats, nobody registered and no hold.
     *
     * @param  array<string, mixed>  $session  Fields of its calendar part.
     */
    private function scriptPage(array $session): void
    {
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['state' => 'published', 'publishedAt' => self::at('-1 day')], $session));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list([]));
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT.'/purchases', 200, A::list([]));
    }

    /**
     * A place on the session's waiting list, as the server lists it to an admin.
     *
     * @param  string  $word  The word its id is made from.
     * @param  string  $state  Where it stands.
     * @param  ?int  $position  Its place in line; null for one ended.
     * @param  ?array<string, mixed>  $person  Whose it is; null for one made without signing in.
     * @param  ?string  $email  The address of one made without signing in.
     * @param  ?string  $offerEnds  Until when a seat is offered; null for none.
     * @return array<string, mixed>
     */
    private static function entry(string $word, string $state, ?int $position, ?array $person, ?string $email = null, ?string $offerEnds = null): array
    {
        return array_filter([
            'id' => A::id($word),
            'etag' => '"rc470732c25f655772ac3760ca1ac6528"', 'session' => ['id' => self::EVENT, 'etag' => '"r5481c5e558c224ec12baa3cbe342e91e"', 'name' => 'Safety class one'], 'quantity' => 1, 'state' => $state,
            'person' => $person, 'position' => $position, 'offerExpiresAt' => $offerEnds, 'offerShared' => $offerEnds === null ? null : false,
            'createdAt' => self::at('-2 hours'), 'endedAt' => $state === 'left' ? self::at('-1 hour') : null, 'email' => $email, 'offersMissed' => 0,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
