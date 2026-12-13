<?php

declare(strict_types=1);

namespace Tests\Feature\MemberRegisterScreens;

use App\Enums\Memberships\MembershipStatus;
use App\Models\Events\Event;
use App\Services\Memberships\MembershipStatusService;
use App\Services\Payments\PaymentMethods;
use Carbon\CarbonImmutable;
use Database\Fixtures\MemberRegisterScreensFixture;
use Database\Fixtures\RegistrationFixture;
use Psr\Clock\ClockInterface;
use Tests\ApiTestCase;
use Tests\Feature\Events\EventsTestCase;
use Tests\Support\Agreements\TestAgreements;

/**
 * The fixture the browser specs of a member registering build with (docs/codingStandards.md, Tests):
 * with the clock moved, each event is after that moment, and readEvent answers each to its member as the
 * panel needs it: the free class may be registered for at no cost; the priced class at the member's price
 * may be registered for, and names to sign the agreement the fixture made, which its area lists; the class
 * of one seat is full; its member is in good standing; where the development payment plugin is not on the
 * machine, as in this run, the member has no saved card and the fixture says so; a second call makes
 * a set of its own; and the class whose course carries an agreement asks it and not the place's agreement, carries the
 * agreement and the handout in that order, and names the agreement to sign to a member registered for it.
 */
final class MemberRegisterScreensFixtureTest extends EventsTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aMemberRegisterScreensPassword';

    public function test_with_the_clock_moved_each_event_is_answered_to_its_member_as_the_panel_needs_it(): void
    {
        $this->travelTo(CarbonImmutable::now()->addDays(40));
        $now = $this->app->make(ClockInterface::class)->now();
        $fixture = $this->app->make(MemberRegisterScreensFixture::class);

        $made = $fixture->events();
        $member = $fixture->member(self::PASSWORD);

        [, $asMember] = $this->signedIn(person: $member['person']);
        $read = fn (Event $event): array => (array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $asMember)->assertStatus(200)->json();
        foreach (['freeClass', 'pricedClass', 'fullClass'] as $name) {
            $this->assertGreaterThan($now, new \DateTimeImmutable((string) $read($made[$name])['meetings'][0]['startsAt']), "The {$name} is after the moved clock.");
        }
        $free = $read($made['freeClass']);
        $this->assertSame(['member', 0], [$free['priceFor'], $free['pricingLevels'][0]['memberPrice']['amount']]);
        $this->assertSame(['registration' => null, 'mayRegister' => true, 'missing' => null, 'toSign' => [], 'paymentUnderWay' => false, 'waitlistEntry' => null, 'mayTakeAttendance' => false, 'maySubmitAttendance' => false, 'mayMoveOrCancel' => false, 'mayMessage' => false, 'maySetLinks' => false, 'others' => []], ApiTestCase::withoutTags($free['yours']));
        $priced = $read($made['pricedClass']);
        $this->assertSame([16000, 22000, true], [$priced['pricingLevels'][0]['memberPrice']['amount'], $priced['pricingLevels'][0]['nonmemberPrice']['amount'], $priced['agreementsAsked']]);
        $this->assertTrue($priced['yours']['mayRegister'], 'Not having signed the agreement holds nobody back.');
        $this->assertSame([['documentId' => $made['placeAgreement']->public_id, 'versionNumber' => 1, 'title' => $this->app->make(TestAgreements::class)->currentVersions([$made['placeAgreement']])[$made['placeAgreement']->id]->title]], ApiTestCase::withoutTags($priced['yours']['toSign']), 'The server names the agreement to sign, then or later.');
        $full = $read($made['fullClass']);
        $this->assertSame(['limit' => 1, 'left' => 0, 'status' => 'full', 'waitlistOpen' => true, 'reservedForWaitlistUntil' => null], ApiTestCase::withoutTags($full['seats']));
        $this->assertSame('eventFull', $full['yours']['missing']['code']);
    }

    public function test_its_member_is_in_good_standing_with_no_card_where_the_development_plugin_is_not_on_the_machine(): void
    {
        $fixture = $this->app->make(MemberRegisterScreensFixture::class);

        $member = $fixture->member(self::PASSWORD);

        $statuses = $this->app->make(MembershipStatusService::class)->getMembershipStatusesAt([$member['membership']], $this->app->make(ClockInterface::class)->now());
        $this->assertSame(MembershipStatus::Good, $statuses[$member['membership']->id]);
        $this->assertFalse($member['card']);
        $this->assertNull($this->app->make(PaymentMethods::class)->savedFor($member['person']));
    }

    public function test_a_second_call_makes_a_set_of_its_own_and_names_its_own_agreement(): void
    {
        $fixture = $this->app->make(MemberRegisterScreensFixture::class);

        $first = $fixture->events();
        $second = $fixture->events();

        $ids = static fn (array $set): array => [$set['freeClass']->public_id, $set['pricedClass']->public_id, $set['fullClass']->public_id];
        $this->assertSame([], array_intersect($ids($first), $ids($second)));
        $this->assertNotSame($first['placeAgreement']->public_id, $second['placeAgreement']->public_id);
    }

    public function test_the_class_whose_course_carries_an_agreement_asks_it_of_a_member_registered_and_not_the_place_s_agreement(): void
    {
        $fixture = $this->app->make(MemberRegisterScreensFixture::class);

        $made = $fixture->courseAgreementClass('Fixturekiln');
        $member = $fixture->member(self::PASSWORD);
        [, $asMember] = $this->signedIn(person: $member['person']);
        $path = '/api/v1/events/'.$made['event']->public_id;
        $before = $this->callOperation('GET', $path, headers: $asMember)->assertStatus(200);
        $this->app->make(RegistrationFixture::class)->registered($made['event'], $member['person']);
        $after = $this->callOperation('GET', $path, headers: $asMember)->assertStatus(200);

        $this->assertTrue($before->json('agreementsAsked'), 'A class always asks them.');
        $this->assertSame([$made['agreement']->public_id, $made['handout']->public_id], array_column((array) $before->json('documents'), 'id'));
        $this->assertSame(['Fixturekiln safety rules', 'Fixturekiln handout'], array_column((array) $before->json('documents'), 'title'));
        $this->assertSame([['documentId' => $made['agreement']->public_id, 'versionNumber' => 1, 'title' => 'Fixturekiln safety rules']], ApiTestCase::withoutTags($after->json('yours.toSign')));
        $this->assertNotNull($after->json('yours.registration.id'));
    }
}
