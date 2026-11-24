<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\People\PersonRecords;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\PlanTerm;
use App\Http\Requests\RecurringItems\ListRecurringItemsRequest;
use App\Models\Items\ItemPrice;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\People\NewPerson;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The search of a Store item's recurring items (docs/design.md ADM-1, SVC-7): `listRecurringItems` and its
 * report keep the holdings whose holder the words find, as the list of people finds a person, each word
 * in the display name, and in the legal name or an email address only for a caller who sees those of
 * everyone; the search is refused to a caller who does not see every holder's account; it keeps to the
 * other filters with it; and a saved view of the report keeps it.
 *
 * Holders are given names of the test's own, since other tests of the run leave people of their own.
 */
final class RecurringItemSearchTest extends ReportsTestCase
{
    /** What a caller who reads the whole of every holding holds. */
    private const array READS_ALL = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MoneyAccountView];

    private ItemFixture $items;

    private RecurringItemFixture $holdings;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->items = $this->app->make(ItemFixture::class);
        $this->holdings = $this->app->make(RecurringItemFixture::class);
    }

    public function test_a_word_of_the_holders_display_name_keeps_their_holdings_and_drops_anothers(): void
    {
        $word = $this->word();
        $term = $this->term();
        $found = $this->holdings->brought($this->holder("Ann {$word}"), $term, null);
        $this->holdings->brought($this->holder('Bo '.$this->word()), $term, null);
        [, $admin] = $this->signedIn(self::READS_ALL);

        $this->assertSame([$found->public_id], $this->listed(['search' => $word], $admin));
    }

    public function test_every_word_asked_is_found(): void
    {
        $word = $this->word();
        $term = $this->term();
        $both = $this->holdings->brought($this->holder("Ann {$word}"), $term, null);
        $this->holdings->brought($this->holder("Bo {$word}"), $term, null);
        [, $admin] = $this->signedIn(self::READS_ALL);

        $this->assertSame([$both->public_id], $this->listed(['search' => "{$word}  ann"], $admin));
    }

    public function test_a_legal_name_and_an_email_address_are_found_only_for_a_caller_who_sees_those_of_everyone(): void
    {
        $word = $this->word();
        $term = $this->term();
        $byLegal = $this->holdings->brought($this->holder('Shown '.$this->word(), "Legal {$word}"), $term, null);
        $byEmail = $this->holdings->brought($this->holder('Shown '.$this->word(), email: strtolower($word).'@example.org'), $term, null);
        [, $admin] = $this->signedIn(self::READS_ALL);
        // A key sees every holder's account but not their profile.
        $accountsAlone = $this->key([Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);

        $this->assertEqualsCanonicalizing([$byLegal->public_id, $byEmail->public_id], $this->listed(['search' => $word], $admin));
        $this->assertSame([], $this->listed(['search' => $word], $accountsAlone), 'Words reach the display name alone.');
    }

    public function test_the_search_is_refused_to_a_caller_who_does_not_see_every_holders_account(): void
    {
        $noAccounts = $this->key([Permission::MembersItemWaitlistEntryView, Permission::MembersRecurringItemView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->callOperation('GET', '/api/v1/recurringItems?search='.$this->word(), null, $noAccounts)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.membership.view');
    }

    public function test_the_search_keeps_to_each_other_filter(): void
    {
        $word = $this->word();
        $item = $this->items->item(numbered: false);
        $term = $this->items->term($item, PlanTerm::Yearly);
        $current = $this->holdings->brought($this->holder("Ann {$word}"), $term, null, 20);
        $lapsed = $this->holdings->brought($this->holder("Bo {$word}"), $term, null, -25);
        $this->holdings->brought($this->holder("Cy {$word}"), $this->term(), null);
        $this->holdings->brought($this->holder('Di '.$this->word()), $term, null);
        [, $admin] = $this->signedIn(self::READS_ALL);
        $soon = (new \DateTimeImmutable($this->app->make(MembershipDays::class)->today()))->modify('+30 days')->format('Y-m-d');
        $itemId = $item->public_id;

        $this->assertSame([$current->public_id, $lapsed->public_id], $this->listed(['search' => $word, 'itemId' => $itemId], $admin));
        $this->assertSame([$current->public_id], $this->listed(['search' => $word, 'itemId' => $itemId, 'state' => 'active'], $admin));
        $this->assertSame([$current->public_id], $this->listed(['search' => $word, 'itemId' => $itemId, 'expiringBefore' => $soon], $admin));
        $this->assertSame([$current->public_id, $lapsed->public_id], $this->listed(['search' => $word, 'itemId' => $itemId, 'included' => 'false'], $admin));
        $this->assertSame([], $this->listed(['search' => $word, 'itemId' => $itemId, 'included' => 'true'], $admin));
        $this->assertSame([$current->public_id, $lapsed->public_id], $this->listed(['search' => $word, 'itemId' => $itemId, 'billedBy' => 'importSource'], $admin));
        $this->assertSame([], $this->listed(['search' => $word, 'itemId' => $itemId, 'billedBy' => 'here'], $admin));
    }

    public function test_the_report_and_a_saved_view_of_it_keep_the_search(): void
    {
        $word = $this->word();
        $term = $this->term();
        $found = $this->holdings->brought($this->holder("Ann {$word}"), $term, null);
        $byLegal = $this->holdings->brought($this->holder('Shown '.$this->word(), "Legal {$word}"), $term, null);
        $this->holdings->brought($this->holder('Bo '.$this->word()), $term, null);
        [, $admin] = $this->signedIn(self::READS_ALL);

        $view = $this->callOperation('POST', '/api/v1/savedViews', ['reportKey' => 'recurringItemList', 'name' => 'View '.$this->word(), 'parameters' => ['search' => $word], 'shared' => false], [...$admin, 'Idempotency-Key' => $this->ids->next()->value])
            ->assertStatus(201)->assertJsonPath('parameters.search', $word);
        $run = $this->callOperation('POST', '/api/v1/reports/recurringItemList/runs', ['parameters' => (array) $view->json('parameters')], $admin)->assertStatus(202);
        $this->assertAnswersAsDeclared($run);

        $holders = array_map(static fn (array $row): string => (string) array_column((array) $row['cells'], 'value', 'column')['holder'], array_values((array) $run->json('result.rows')));
        $this->assertSame([$this->holderName($found), $this->holderName($byLegal)], $holders, 'A run is worked for no caller, so its words reach the legal name.');
    }

    /**
     * Call an operation, as the base class does, forgetting the list's form request after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListRecurringItemsRequest::class);

        return $response;
    }

    /**
     * The ids of the holdings the list gives under some filters, in its order.
     *
     * @param  array<string, string>  $filters  The filters, by name.
     * @param  array<string, string>  $headers  Who asks.
     * @return list<string>
     */
    private function listed(array $filters, array $headers): array
    {
        $response = $this->callOperation('GET', '/api/v1/recurringItems?'.http_build_query([...$filters, 'limit' => 200]), null, $headers)->assertStatus(200);
        $this->assertAnswersAsDeclared($response);

        return array_values(array_map(strval(...), (array) $response->json('items.*.id')));
    }

    /**
     * A word no other test gives a name.
     */
    private function word(): string
    {
        return 'Zq'.$this->ids->next()->value;
    }

    /**
     * A yearly term of a new item without units.
     */
    private function term(): ItemPrice
    {
        return $this->items->term($this->items->item(numbered: false), PlanTerm::Yearly);
    }

    /**
     * A holder with a display name of the test's own.
     *
     * @param  string  $displayName  The name other people see.
     * @param  ?string  $legalName  Their legal name; a made-up one when null.
     * @param  ?string  $email  Their email address; a made-up one when null.
     */
    private function holder(string $displayName, ?string $legalName = null, ?string $email = null): Person
    {
        $tail = $this->ids->next()->value;

        return $this->app->make(PersonRecords::class)->create(new NewPerson(
            $legalName ?? "Sample Person {$tail}",
            dateOfBirth: $this->people->bornYearsAgo(34),
            email: $email ?? "person-{$tail}@example.org",
            displayName: $displayName,
        ));
    }

    /**
     * The name of a holding's holder, as a row shows it.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function holderName(RecurringItem $holding): string
    {
        return (string) $this->stored(Person::class)->whereKey($holding->holder_person_id)->value('display_name');
    }
}
