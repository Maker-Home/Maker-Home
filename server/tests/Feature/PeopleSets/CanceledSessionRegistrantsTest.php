<?php

declare(strict_types=1);

namespace Tests\Feature\PeopleSets;

use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Broadcasts\BroadcastAudience;
use App\Services\MailingLists\MailingListRecipients;
use App\Services\Sessions\SessionRepository;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;
use Carbon\CarbonImmutable;
use Database\Fixtures\BroadcastFixture;
use Database\Fixtures\MailingListFixture;
use Tests\Feature\Registrations\RegistrationsTestCase;

/**
 * The people registered for a session hold nobody from the moment the session is canceled (docs/design.md
 * MSG-3, MSG-4, EVT-8), by the session's own state, while its registrations still stand because the job that
 * cancels them has not run. A look back at a moment before the cancel still answers who was registered.
 */
final class CanceledSessionRegistrantsTest extends RegistrationsTestCase
{
    private PeopleSets $sets;

    private PeopleSetChoice $set;

    private Session $session;

    private Person $registered;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->sets = $this->app->make(PeopleSets::class);
        $this->session = $this->sessionWithAgeLines([], $this->at(10));
        $this->registered = $this->member();
        $this->registrations->registered($this->session, $this->registered);
        $this->set = new PeopleSetChoice(PeopleSetKey::SessionRegistrants, $this->session->public_id);
    }

    public function test_a_list_of_the_registrants_holds_nobody_once_the_event_is_canceled(): void
    {
        $list = $this->app->make(MailingListFixture::class)->computed($this->set);
        $this->assertSame([$this->registered->id], array_map(static fn (Person $person): int => $person->id, $this->sets->people($this->set)));
        $this->cancel();

        $this->assertSame([], $this->sets->people($this->set), 'The registration still stands, yet the set holds nobody.');
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $this->session->id)->whereNull('canceled_at')->count());
        $this->assertSame([], $this->app->make(MailingListRecipients::class)->peopleOf([$list]), 'The list made before the cancel holds nobody.');
    }

    public function test_a_broadcast_to_a_list_of_the_registrants_counts_nobody_once_the_event_is_canceled(): void
    {
        $list = $this->app->make(MailingListFixture::class)->computed($this->set);
        $broadcast = $this->app->make(BroadcastFixture::class)->draft([$list]);
        $audience = $this->app->make(BroadcastAudience::class);
        $this->assertSame(['email' => 1], $audience->counts($broadcast, [BroadcastChannel::Email]));
        $this->cancel();

        $this->assertSame(['email' => 0], $audience->counts($broadcast, [BroadcastChannel::Email]));
    }

    public function test_a_look_back_before_the_cancel_still_finds_the_person_registered_then(): void
    {
        $before = CarbonImmutable::now()->toDateTimeImmutable();
        $this->travelTo($this->today->setTime(12, 5));
        $this->cancel();
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $this->assertTrue($this->sets->contains($this->set, $this->registered, $before));
        $this->assertFalse($this->sets->contains($this->set, $this->registered, $now));
    }

    /**
     * Cancel the session alone, as the admin's cancel does before its job cancels the registrations.
     */
    private function cancel(): void
    {
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($this->session, 'The room is closed.'));
    }
}
