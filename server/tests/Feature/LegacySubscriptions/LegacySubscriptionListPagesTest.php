<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * listLegacySubscriptions is cut to its caller and kept to `paymentLate` before its page is cut
 * (docs/design.md PAY-58, API-5, SEC-10, R129): a caller who does not see everyone's name and money is
 * given the subscriptions of the people they see and nobody else's, in full pages, kept to `paymentLate`
 * too; an admin's list kept to `paymentLate` gives full pages of exactly the late ones, or the rest; the cut
 * costs the same statements however many subscriptions there are, and `paymentLate` three reads of the
 * reports for each active one.
 */
final class LegacySubscriptionListPagesTest extends LegacySubscriptionsTestCase
{
    /** What an admin who sees every subscription's person holds. */
    private const array ADMIN = [Permission::MoneyLegacySubscriptionView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView];

    public function test_a_caller_who_sees_some_people_is_given_their_subscriptions_alone_in_full_pages(): void
    {
        // Each member is made on a later billing day, so the others' payments are late and the caller's is not.
        $others = [$this->subscribed('I-SUB-CUT-A-'), $this->subscribed('I-SUB-CUT-B-')];
        $own = $this->subscribed('I-SUB-CUT-OWN-');
        [, $as] = $this->signedIn([Permission::MoneyLegacySubscriptionView], person: $own['person']);
        [, $admin] = $this->signedIn(self::ADMIN);

        $this->assertSame([[$own['id']]], $this->pages('/api/v1/legacySubscriptions?limit=1', $as), 'Their own subscription alone, on one page with no cursor past it.');
        $this->assertSame([], array_merge(...$this->pages('/api/v1/legacySubscriptions?limit=1&personId='.$others[0]['person']->public_id, $as)), 'Another person\'s is not given.');
        $this->assertSame([[$own['id']]], $this->pages('/api/v1/legacySubscriptions?limit=1&paymentLate=false', $as));
        $this->assertSame([[]], $this->pages('/api/v1/legacySubscriptions?limit=1&paymentLate=true', $as), 'The others\' late payments are not counted for them.');
        $this->assertSame([[$others[1]['id']]], $this->pages('/api/v1/legacySubscriptions?limit=1&personId='.$others[1]['person']->public_id, $admin), 'An admin who sees everyone is given anyone\'s.');
    }

    public function test_an_admin_s_list_kept_to_payment_late_gives_full_pages_of_exactly_the_late_ones_or_the_rest(): void
    {
        $late = [$this->subscribed('I-SUB-LATE-A-'), $this->subscribed('I-SUB-LATE-B-'), $this->subscribed('I-SUB-LATE-C-')];
        $this->travel(40)->days();
        $paid = $this->subscribed('I-SUB-PAID-');
        [, $admin] = $this->signedIn(self::ADMIN);
        $lateIds = array_map(static fn (array $one): string => $one['id'], $late);

        $lateList = $this->pages('/api/v1/legacySubscriptions?limit=2&paymentLate=true', $admin);
        $onTime = $this->pages('/api/v1/legacySubscriptions?limit=2&paymentLate=false', $admin);

        foreach ([$lateList, $onTime] as $pages) {
            foreach (array_slice($pages, 0, -1) as $page) {
                $this->assertCount(2, $page, 'Every page but the last is full.');
            }
            $this->assertNotSame([], $pages[count($pages) - 1], 'No empty page follows the last subscription.');
        }
        $this->assertSame([], array_diff($lateIds, array_merge(...$lateList)), 'Every late one is on the late list.');
        $this->assertNotContains($paid['id'], array_merge(...$lateList));
        $this->assertContains($paid['id'], array_merge(...$onTime));
        $this->assertSame([], array_intersect($lateIds, array_merge(...$onTime)), 'No late one is on the list of the rest.');
    }

    public function test_the_cut_costs_the_same_statements_however_many_subscriptions_and_payment_late_a_fixed_few_for_each(): void
    {
        $own = $this->subscribed('I-SUB-COST-OWN-');
        $this->subscribed('I-SUB-COST-A-');
        $statements = [$this->statementsOfBoth($own['person'])];
        foreach (range(1, 2) as $round) {
            $this->subscribed('I-SUB-COST-'.$round.'A-');
            $this->subscribed('I-SUB-COST-'.$round.'B-');
            $statements[] = $this->statementsOfBoth($own['person']);
        }

        $this->assertSame([$statements[0][0], $statements[0][0]], [$statements[1][0], $statements[2][0]], 'Four more subscriptions cost the cut page nothing more: the people are asked in one batch.');
        $step = $statements[1][1] - $statements[0][1];
        $this->assertGreaterThan(0, $step);
        $this->assertSame([6, 6], [$step, $statements[2][1] - $statements[1][1]], 'Each active subscription costs the late list three reads of its reports.');
    }

    /**
     * The statements of a page of the list cut to one person who sees their own alone, and those that
     * read the reports of an admin's page kept to active subscriptions whose payment is not late, each
     * caller signed in now and its first call not counted.
     *
     * @param  Person  $own  The person who sees their own alone.
     * @return array{0: int, 1: int}
     */
    private function statementsOfBoth(Person $own): array
    {
        [, $as] = $this->signedIn([Permission::MoneyLegacySubscriptionView], person: $own);
        [, $admin] = $this->signedIn(self::ADMIN);
        $cut = fn (): TestResponse => $this->callOperation('GET', '/api/v1/legacySubscriptions?limit=1', headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $kept = fn (): TestResponse => $this->callOperation('GET', '/api/v1/legacySubscriptions?limit=1&paymentLate=false&status=active', headers: $admin)->assertStatus(200)->assertJsonCount(1, 'items');
        $cut();
        $kept();

        return [$this->statementsOf($cut), $this->statementsOf($kept, 'legacy_subscription_reports')];
    }

    /**
     * A member whose subscription at the payment company paid once now.
     *
     * @param  string  $prefix  The start of the company's id for the subscription.
     * @return array{person: Person, id: string}
     */
    private function subscribed(string $prefix): array
    {
        ['person' => $person, 'email' => $email] = $this->member();
        $key = $prefix.$this->ids->next()->value;
        $this->send($this->paymentReport($key, 'PAY-'.$key, 2500, $email));

        return ['person' => $person, 'id' => $this->subscription($key)->public_id];
    }

    /**
     * Every page of a list, each as the ids of its items, read by following its cursor.
     *
     * @param  string  $path  The list's path, with its query.
     * @param  array<string, string>  $headers  The caller.
     * @return list<list<string>>
     */
    private function pages(string $path, array $headers): array
    {
        $pages = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $path.($cursor === null ? '' : '&cursor='.rawurlencode($cursor)), headers: $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
            $pages[] = array_values(array_map(static fn (mixed $item): string => is_array($item) ? (string) $item['id'] : '', (array) $page->json('items')));
            $next = $page->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $pages;
    }

    /**
     * How many statements a call runs, or of them those that read one table.
     *
     * @param  \Closure(): mixed  $call  The call.
     * @param  ?string  $table  The table; null for every statement.
     */
    private function statementsOf(\Closure $call, ?string $table = null): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use ($table, &$count): void {
            if ($table === null || str_contains($query->sql, '"'.$table.'"')) {
                $count++;
            }
        });
        $call();

        return $count;
    }
}
