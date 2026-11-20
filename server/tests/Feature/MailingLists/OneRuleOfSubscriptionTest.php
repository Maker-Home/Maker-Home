<?php

declare(strict_types=1);

namespace Tests\Feature\MailingLists;

use App\Enums\MailingLists\ListSubscriptionWay;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Models\MailingLists\MailingList;
use App\Models\MailingLists\MessageAddress;
use App\Services\MailingLists\ListSubscriptions;
use Carbon\CarbonImmutable;

/**
 * Who is on a list is decided by one rule (docs/design.md MSG-3, MSG-5): the addresses a subscribed list
 * is sent to, those of some addresses it is sent to, and those of some addresses no unsubscribe keeps
 * from a list agree for every address, through a subscription and an unsubscribe at the very same
 * moment, a subscription again after it, and an address given in another case of letters.
 */
final class OneRuleOfSubscriptionTest extends MailingListsTestCase
{
    public function test_the_three_reads_of_who_is_on_a_list_agree_for_every_address(): void
    {
        $this->travelTo(CarbonImmutable::now());
        $subscriptions = $this->app->make(ListSubscriptions::class);
        $list = $this->lists->subscribed();
        $sameMoment = $this->lists->address();
        $everyListThenAgain = $this->lists->address();
        $neverActed = $this->lists->address();
        $mixedCase = $this->lists->newAddress();
        $otherCase = $subscriptions->address(mb_strtoupper($mixedCase));
        $addresses = [$sameMoment, $everyListThenAgain, $neverActed, $otherCase];

        $this->assertTrue($subscriptions->subscribe($list, $sameMoment, ListSubscriptionWay::Portal));
        $this->assertTrue($subscriptions->unsubscribe($sameMoment, $list, ListUnsubscribeWay::Portal));
        $this->assertTrue($subscriptions->subscribe($list, $everyListThenAgain, ListSubscriptionWay::Portal));
        $this->assertTrue($subscriptions->unsubscribe($everyListThenAgain, null, ListUnsubscribeWay::Portal));
        $this->assertTrue($subscriptions->subscribe($list, $everyListThenAgain, ListSubscriptionWay::Portal), 'Chosen again at the same moment, the unsubscribe still wins.');
        $this->assertTrue($subscriptions->subscribe($list, $otherCase, ListSubscriptionWay::Portal));

        $this->assertAgree($subscriptions, $list, $addresses, [$otherCase->id], 'At the moment of every act.');

        $this->travel(1)->seconds();
        $this->assertTrue($subscriptions->subscribe($list, $everyListThenAgain, ListSubscriptionWay::Portal));
        $found = $subscriptions->findAddress($mixedCase);
        $this->assertNotNull($found);
        $this->assertSame($otherCase->id, $found->id, 'An address in another case of letters is the same record.');
        $this->assertTrue($subscriptions->unsubscribe($found, $list, ListUnsubscribeWay::Portal));

        $this->assertAgree($subscriptions, $list, $addresses, [$everyListThenAgain->id], 'A moment later.');
    }

    /**
     * Assert that the three reads agree with each other and with what is expected: every address with a
     * subscription is on the list by each read, or by none, and an address that never acted is kept off
     * by no unsubscribe though it is on no subscribed list.
     *
     * @param  ListSubscriptions  $subscriptions  The reads.
     * @param  MailingList  $list  A subscribed list.
     * @param  list<MessageAddress>  $addresses  The addresses, the last but one never acted.
     * @param  list<int>  $expected  The row keys of those the list is sent to.
     * @param  string  $when  Which moment it is, for a failure.
     */
    private function assertAgree(ListSubscriptions $subscriptions, MailingList $list, array $addresses, array $expected, string $when): void
    {
        $keys = array_map(static fn (MessageAddress $address): int => $address->id, $addresses);
        $to = array_values(array_intersect(array_map(static fn (MessageAddress $address): int => $address->id, $subscriptions->subscribedTo($list)), $keys));
        $among = $subscriptions->subscribedAmong($list, $addresses);
        $notUnsubscribed = $subscriptions->notUnsubscribedAmong($list, $addresses);
        $neverActed = $addresses[count($addresses) - 2]->id;
        sort($to);
        sort($among);
        sort($expected);

        $this->assertSame($expected, $to, $when.' The list.');
        $this->assertSame($expected, $among, $when.' Among the addresses.');
        $this->assertSame([...array_filter($keys, static fn (int $key): bool => in_array($key, $expected, true) || $key === $neverActed)], $notUnsubscribed, $when.' Kept off by no unsubscribe.');
    }
}
