<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\MailingLists\ListSubscriptionWay;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Enums\People\SuppressionReason;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\People\Person;
use App\Services\MailingLists\ListSubscriptions;
use App\Services\MailingLists\MailingListRecipients;
use App\Services\MailingLists\MailingListRepository;
use App\Services\Notifications\SuppressionListService;
use App\Support\MailingLists\MailingListChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * Who a message to mailing lists goes to (docs/design.md MSG-3, MSG-4, MSG-5, MSG-6; decisions 46 to 48 of
 * the plan): a computed list is right the moment standing changes; an address unsubscribed is in no list,
 * whatever lists it is on, until its owner's own later choice; several lists give each address once;
 * nothing goes to an address on the do-not-send list, to a person with no address known to be theirs, or
 * from a retired list.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RecipientsTest extends MailingListsTestCase
{
    #[Group('slow')]
    public function test_a_computed_list_is_right_the_moment_standing_changes(): void
    {
        $plan = $this->fixture->plan();
        $membership = $this->fixture->inGoodStanding($plan);
        $member = $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
        $address = $this->knownAddress($member);
        $onPlan = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::OnPlan, $plan->public_id));
        $good = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $recipients = $this->app->make(MailingListRecipients::class);

        $this->assertContains($address, $this->addressesOf($recipients->of([$good])));
        $this->assertSame([$address], $this->addressesOf($recipients->of([$onPlan])));
        $this->assertSame($member->id, $recipients->of([$onPlan])[0]->person?->id);

        $this->travelTo(now()->addYears(2));

        $this->assertNotContains($address, $this->addressesOf($recipients->of([$good])), 'A lapsed member is on the list no more, with nothing run.');
        $this->assertSame([], $recipients->of([$onPlan]));
    }

    #[Group('slow')]
    public function test_an_unsubscribed_address_is_in_no_recipient_list_whatever_lists_it_is_on(): void
    {
        [, $address] = $this->knownMember();
        $members = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $newsletter = $this->lists->subscribed();
        $other = $this->lists->subscribed();
        $subscriptions = $this->app->make(ListSubscriptions::class);
        $record = $subscriptions->address($address);
        $this->lists->subscribedTo($other, $this->lists->subscribedTo($newsletter, $record));
        $recipients = $this->app->make(MailingListRecipients::class);
        $this->assertCount(1, array_filter($this->addressesOf($recipients->of([$members, $newsletter, $other])), static fn (string $sent): bool => $sent === $address), 'On three lists, one copy.');

        $this->travel(1)->seconds();
        $subscriptions->unsubscribe($record, null, ListUnsubscribeWay::OneClick);

        foreach ([[$members], [$newsletter], [$other], [$members, $newsletter, $other]] as $lists) {
            $this->assertNotContains($address, $this->addressesOf($recipients->of($lists)));
        }
        $this->travel(1)->seconds();
        $this->assertFalse($subscriptions->subscribe($members, $record, ListSubscriptionWay::Portal), 'A computed list is chosen again only by a person in its set.');
        $this->assertTrue($subscriptions->subscribe($members, $record, ListSubscriptionWay::Portal, true));
        $this->assertContains($address, $this->addressesOf($recipients->of([$members])), 'The owner\'s own later choice brings back that list.');
        $this->assertNotContains($address, $this->addressesOf($recipients->of([$newsletter, $other])));
    }

    #[Group('slow')]
    public function test_an_unsubscribe_from_one_computed_list_leaves_the_others(): void
    {
        [, $address] = $this->knownMember();
        $good = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $members = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStandingOrGrace));
        $record = $this->app->make(ListSubscriptions::class)->address($address);

        $this->assertTrue($this->app->make(ListSubscriptions::class)->unsubscribe($record, $good, ListUnsubscribeWay::Portal, true));

        $recipients = $this->app->make(MailingListRecipients::class);
        $this->assertNotContains($address, $this->addressesOf($recipients->of([$good])));
        $this->assertContains($address, $this->addressesOf($recipients->of([$members])));
    }

    public function test_nobody_on_the_do_not_send_list_with_no_known_address_or_on_a_retired_list_is_sent_anything(): void
    {
        [, $listed] = $this->knownMember();
        DB::transaction(fn (): bool => $this->app->make(SuppressionListService::class)->add($listed, SuppressionReason::Bounced, null));
        $unknown = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();
        $good = $this->lists->computed(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $newsletter = $this->lists->subscribed();
        $subscribed = $this->lists->subscribedTo($newsletter);
        $recipients = $this->app->make(MailingListRecipients::class);
        $sent = $this->addressesOf($recipients->of([$good]));

        $this->assertNotContains($listed, $sent);
        $this->assertNull($recipients->addressOf($unknown), 'An address the person typed and never confirmed is nobody\'s known address.');
        $this->assertSame([$subscribed->address], $this->addressesOf($recipients->of([$newsletter])));
        $this->assertSame(1, $recipients->size($newsletter));
        $this->assertSame([$newsletter->id => 1, $good->id => count($sent)], $recipients->sizes([$good, $newsletter]), 'A page\'s sizes count each list as its recipients are, the do-not-send list left out.');

        $this->assertNotInstanceOf(Refusal::class, $this->app->make(MailingListRepository::class)->change($newsletter, new MailingListChange(retire: true)));
        $this->assertSame([], $recipients->of([$newsletter]));
        $this->assertSame(0, $recipients->size($newsletter->refresh()));
    }
}
