<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Contracts\ActorContext;
use App\Contracts\RateLimits\FailureLimit;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\Search\SearchEngine;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\CredentialType;
use App\Enums\Integrations\PluginFaultType;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Models\AccessCards\AccessCard;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Models\RateLimits\BlockedAddress;
use App\Providers\IntegrationsServiceProvider;
use App\Services\Contract\ContractFiles;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Payments\Charger;
use App\Services\Payments\PaymentMethods;
use App\Services\Scheduling\SchedulerRuns;
use App\Services\Search\GuardedSearchEngine;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Api\CursorPager;
use App\Support\Api\MergedPager;
use App\Support\Api\NoFailureLimit;
use App\Support\Api\PageRequest;
use App\Support\Api\RecordTag;
use App\Support\Api\RequestMemo;
use App\Support\Api\SectionPager;
use App\Support\Audit\Actor;
use App\Support\Integrations\InstalledPlugin;
use Database\Fixtures\AccessCardFixture;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\IntegrationScreensFixture;
use Database\Fixtures\ItemFixture;
use Database\Fixtures\RecurringItemFixture;
use Database\Fixtures\SampleAdminFixture;
use Database\Fixtures\Samples\SampleSetLoader;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\Samples\SampleSize;
use Database\Fixtures\SecurityScreensFixture;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedReauthentications;
use Tests\Support\Database\ClassDatabaseOfItsOwn;
use Tests\Support\Search\FakeSearchEngine;
use Tests\Support\Search\FakeSearchEngineState;

/**
 * Every filter a list offers, and every cut of a list to its caller, is applied before its page is cut
 * (docs/design.md API-5): nothing is filtered, dropped or cut after a page is read. Every paged list pages
 * through one of four shared pagers, {@see CursorPager::page()}, {@see CursorPager::slice()},
 * {@see SectionPager} and {@see MergedPager}, which lint's standards rules hold every list to; what is a
 * list's own is its query and its order. So the shared code is proven once for each pager and each list's
 * own once for each list. The test loads the sample set and, as the sample admin, calls every paged list of
 * the contract.
 *
 * Each list is read whole at the largest page, each page asked for the list's total: every page but the
 * last is full, no item comes twice, every page says the total, and the read is given exactly that many
 * items (API-5), or, where the list holds more than the most a total counts, says that most and that it
 * holds more, and the read is given more. Then each list steps across the end of its first page at `limit`
 * 2 and back: the first page is full and answers no `previousCursor`; the page after it holds none of its
 * items and answers one; the two together are the list's first items as the whole read gave them;
 * and the page before the second is the first again, in order. An order that does not break a tie lets
 * the cursor of a page's last item skip, or give again, the items tied with it: the step finds it where a
 * tie stands at the end of the first page, and the whole read where one stands at the end of a page of
 * the largest size, by the count against the total.
 *
 * The one list each pager is proven on ({@see PAGERS}) is walked whole at `limit` 2 in place of the step,
 * to its end by its `nextCursor` and back to its first page by each page's `previousCursor`: every page
 * but the last holds exactly two items, no item is given twice, the walk ends, every page says the total
 * and the walk is given exactly that many, the first page answers no `previousCursor` and every later page
 * one, and each page reached going back holds the items of the page before it going forward, in order,
 * and the first reached going back answers no `previousCursor`.
 *
 * The walk's own reads add to two lists as it goes, the audit trail's recorded readings and the system log
 * ({@see GROWING}): their total may grow from page to page and never fall, the items read are at least the
 * first page's total and at most the last's, the two pages of the step are a run of the list read again
 * after them, and the first page reached going back still holds the items it held and may answer a
 * `previousCursor` to the lines added since. Every other list's total is the same on every page.
 *
 * A list whose path names a record is tried first for the records the database ranks highest by how many
 * of what the list shows each holds ({@see RANKED}), then for the sample admin where it is a person's list,
 * and then for the first 25 records of the list at the path before it, in that list's order, until one
 * holds three records or more, and tried for that one, so `/people/{personId}/payments` is tried for the
 * people of `/people`. A person's list the admin is refused is called as that person. The admin is given
 * three each of what the samples make none or few of, by the fixtures the tests already have: personal
 * tokens, sign-ins, access cards and recurring items of their own, and blocked addresses and webhook
 * subscriptions; and three each of what only the scheduler, a failure or a person signed in makes, by the
 * parts that record them: a scheduled job's runs, a plugin's faults, and schedules of a report. A
 * required filter is given a value the samples answer: the sample family's name for a search, and four
 * weeks either side of today for a span of days, which a list that asks a span or a preset in its place is
 * given too. The admin has just proven who they are again, as a list of sensitive records asks. The search
 * engine is the fake in memory, written from the samples.
 *
 * It loads the whole sample set a development site loads, with the development plugins listed, as the
 * permission tests do: the small set a test run's load gives leaves the lists of payments, disputes, cases
 * and most people's records with too few to cross a page.
 *
 * A list the samples leave with fewer than three records, or that the sample admin is not answered, proves
 * nothing of its pages. Each is named by the last test, which is skipped with their names, so the run's
 * output says how many lists were not walked. A pager's own list that is not walked fails the first test.
 *
 * A list reads each fact of its rows once for the page (API-5, P6): its statements stay level as its rows
 * grow. Each list tried is read again at `limit` 1 and at as many of its records as it holds, at most
 * {@see MOST_MEASURED}, each called once before it is counted, and the statements of each call are counted
 * by their shape and the class that asked them. A list asks again for its rows where its larger page costs
 * more than {@see ALLOWANCE} statement beyond its page of one and a shape is asked at least twice more, and
 * once more for every two rows added; the second test fails it, naming each such shape, unless it is in
 * {@see NOT_LEVEL}, the findings not mended yet, which fails a list it names that is level now.
 *
 * It takes more than two seconds, so it is in the group slow, which the default run leaves out and a landing runs. The
 * variable of the environment {@see ONLY} names the only lists to walk, so one list can be tried alone.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
#[Group('slow')]
final class EveryListTest extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;

    /** The lists the walk's own reads add to as it goes, whose total alone may grow between pages. */
    private const array GROWING = ['listAuditEntries', 'listLogEntries'];

    /**
     * The lists that read again for each row they give, by their operation, each with the statements it was
     * measured to add for each row: each is a finding to mend by reading the fact once for the page. A list
     * not named here that reads again for its rows fails the test, and one named here that no longer does
     * fails it until it is taken out, so the list only shrinks.
     *
     * @var array<string, int>
     */
    private const array NOT_LEVEL = [
        // Each queue is counted by its own reader; the faults queue's reads two backup runs and the plugins twice. The queues are a fixed catalogue.
        'listQueues' => 2,
    ];

    /**
     * The one list each shared pager is proven on by a whole walk at the small page, there and back, by
     * its operation: a list of rows by {@see CursorPager::page()}, the certifications people hold, ordered
     * by a name with ties broken by the row; a list held in memory by {@see CursorPager::slice()}, the
     * plugins; a list of sections by {@see SectionPager}, the scheduled jobs, the built-in jobs in memory
     * then the rows a person scheduled, so the walk crosses from a list into a query and back; and a list
     * merged from sources by {@see MergedPager}, a person's activity, the only one. Each is the list of its
     * pager the samples fill with the fewest records that still cross many pages.
     *
     * @var list<string>
     */
    private const array PAGERS = ['listCertificationHoldings', 'listPlugins', 'listScheduledJobs', 'listPersonActivity'];

    /**
     * The query a list is measured with beside what it requires, by its operation.
     *
     * @var array<string, array<string, string>>
     */
    private const array MEASURED_WITH = [
        // Its batched reads of past classes run once a page, and the default newest first puts a class to come on the page of one.
        'listPersonEventRegistrations' => ['sort' => 'createdAt'],
    ];

    /** The page size every list is asked for. */
    private const int LIMIT = 2;

    /** How many of the application's callers of a statement name it, nearest first. */
    private const int ASKERS = 6;

    /** The most statements a list's larger page may cost beyond its page of one and be level whatever it asks. */
    private const int ALLOWANCE = 1;

    /** The most items of the larger page whose statements are counted against a page of one. */
    private const int MOST_MEASURED = 10;

    /** The fewest records a list must hold for its walk to cross a page and prove something. */
    private const int FEWEST = 3;

    /** The most pages a walk reads before it is held not to end. */
    private const int MOST_PAGES = 100_000;

    /** The most records of a path's type a list is tried for, in their list's order, until one fills three pages' worth. */
    private const int CANDIDATES = 25;

    /**
     * For a list whose path names a record, the statement that ranks the records of that type by how many
     * of what the list shows each holds, the most first, as their public ids: those records are tried
     * before any other.
     *
     * @var array<string, string>
     */
    private const array RANKED = [
        '/api/v1/certificationHoldings/{certificationHoldingId}/grants' => 'SELECT h.public_id FROM certification_grants g JOIN certification_holdings h ON h.id = g.certification_holding_id GROUP BY h.public_id',
        '/api/v1/discountCodes/{discountCodeId}/claims' => 'SELECT c.public_id FROM discount_redemptions r JOIN discount_codes c ON c.id = r.discount_code_id GROUP BY c.public_id',
        '/api/v1/events/{eventId}/accessRecords' => 'SELECT e.public_id FROM access_records r JOIN events e ON e.id = r.event_id GROUP BY e.public_id',
        '/api/v1/events/{eventId}/changeRequests' => 'SELECT e.public_id FROM event_change_requests r JOIN events e ON e.id = r.event_id GROUP BY e.public_id',
        '/api/v1/events/{eventId}/checkIns' => 'SELECT e.public_id FROM event_check_ins c JOIN event_registrations r ON r.id = c.event_registration_id JOIN events e ON e.id = r.event_id GROUP BY e.public_id',
        '/api/v1/events/{eventId}/purchases' => 'SELECT e.public_id FROM event_purchases p JOIN events e ON e.id = p.event_id GROUP BY e.public_id',
        '/api/v1/events/{eventId}/signatureRequests' => 'SELECT e.public_id FROM signature_requests s JOIN event_check_ins c ON c.id = s.event_check_in_id JOIN event_registrations r ON r.id = c.event_registration_id JOIN events e ON e.id = r.event_id GROUP BY e.public_id',
        '/api/v1/events/{eventId}/timeEntries' => 'SELECT e.public_id FROM event_time_entries t JOIN event_meetings m ON m.id = t.meeting_id JOIN events e ON e.id = m.event_id GROUP BY e.public_id',
        '/api/v1/events/{eventId}/waitlistEntries' => 'SELECT e.public_id FROM event_waitlist_entries w JOIN events e ON e.id = w.event_id GROUP BY e.public_id',
        '/api/v1/events/{eventId}/walkInCodes' => 'SELECT e.public_id FROM event_walk_in_codes w JOIN events e ON e.id = w.event_id GROUP BY e.public_id',
        '/api/v1/memberships/{membershipId}/freeMonthGrants' => 'SELECT m.public_id FROM free_month_grants g JOIN memberships m ON m.id = g.membership_id GROUP BY m.public_id',
        '/api/v1/people/{personId}/badgeEnrollments' => 'SELECT p.public_id FROM badge_enrollments b JOIN people p ON p.id = b.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/eventWaitlistEntries' => 'SELECT p.public_id FROM event_waitlist_entries w JOIN people p ON p.id = w.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/identityChecks' => 'SELECT p.public_id FROM identity_checks c JOIN people p ON p.id = c.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/instructorEarnings' => 'SELECT p.public_id FROM instructor_earnings i JOIN people p ON p.id = i.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/instructorPayments' => 'SELECT p.public_id FROM instructor_payments i JOIN people p ON p.id = i.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/itemWaitlistEntries' => 'SELECT p.public_id FROM item_waitlist_entries w JOIN people p ON p.id = w.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/memberships' => 'SELECT p.public_id FROM memberships m JOIN people p ON p.id = m.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/noShows' => 'SELECT p.public_id FROM event_no_shows n JOIN event_registrations r ON r.id = n.event_registration_id JOIN people p ON p.id = r.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/recoveryCases' => 'SELECT p.public_id FROM recovery_cases c JOIN people p ON p.id = c.payer_person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/signatureRequests' => 'SELECT p.public_id FROM signature_requests s JOIN people p ON p.id = s.person_id GROUP BY p.public_id',
        '/api/v1/people/{personId}/taughtEvents' => 'SELECT p.public_id FROM event_instructors i JOIN people p ON p.id = i.person_id GROUP BY p.public_id',
    ];

    /** How many of the records a statement of {@see RANKED} ranks highest are tried first. */
    private const int RANKED_TRIED = 3;

    /** The variable of the environment that names the only lists to walk, by their operations, separated by commas; unset or empty walks every list. */
    private const string ONLY = 'MH_EVERY_LIST_ONLY';

    /** The sample admin's public id, the first person a list of a person's records is tried for. */
    private string $adminId = '';

    /** @var array<string, array<string, string>> The headers of each sample person signed in, by their id. */
    private array $people = [];

    /** @var array<string, mixed> The contract, as committed. */
    private array $contract = [];

    /** @var ?list<array{0: string, 1: string}> Each statement run while counting, by its shape and the class that asked it; null while not counting. */
    private ?array $recorded = null;

    /** @var array<string, array{one: int, more: int, size: int, shapes: array<string, array{0: int, 1: string}>}> What each walked list's first page cost, by its operation. */
    private array $measured = [];

    /**
     * @return array{notWalked: list<string>, measured: array<string, array{one: int, more: int, size: int, shapes: array<string, array{0: int, 1: string}>}>} Each list not walked, by its operation and why, and what each walked list's first page cost.
     */
    public function test_every_page_of_every_list_but_its_last_is_full_and_no_item_comes_twice(): array
    {
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5c::1']);
        $this->app->make(StoredSettings::class)->refresh();
        $this->loadWorld();
        $this->bindSearchEngine();
        [$exit, $output] = $this->runCommand('mh:search:rebuild');
        $this->assertSame(0, $exit, $output);
        // The walk makes thousands of reads from one caller.
        foreach (RateLimitClass::cases() as $class) {
            RateLimiter::for($class->value, static fn (): Limit => Limit::none());
        }
        $this->app->instance(FailureLimit::class, new NoFailureLimit);
        // The admin has just proven who they are again, as a list of sensitive records asks.
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = true;
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
        $this->contract = ContractFiles::read($this->app->make(ContractFiles::class)->contractPath());
        $this->listenForStatements();

        $admin = $this->asSystem(fn (): Person => $this->app->make(SampleAdminFixture::class)->sampleAdmin());
        $callers = $this->app->make(CallerFixture::class);
        $headers = $this->asSystem(static fn (): array => $callers->admin($admin))['headers'];
        $this->adminId = $admin->public_id;
        // The admin's own records that the samples make none or few of, each by the fixture the tests already have.
        $cards = $this->app->make(AccessCardFixture::class);
        $security = $this->app->make(SecurityScreensFixture::class);
        $integrations = $this->app->make(IntegrationScreensFixture::class);
        $items = $this->app->make(ItemFixture::class);
        $recurring = $this->app->make(RecurringItemFixture::class);
        for ($made = 0; $made < self::FEWEST; $made++) {
            $this->asSystem(static fn (): array => $callers->withPersonalToken($admin));
            $this->asSystem(static fn (): array => $callers->signedIn($admin));
            $this->asSystem(static fn (): AccessCard => $cards->assign($admin));
            $this->asSystem(static fn (): BlockedAddress => $security->blockedAddress());
            $this->asSystem(static fn (): array => $integrations->subscription());
            $this->asSystem(static fn (): RecurringItem => $recurring->given($admin, $items->term($items->item(numbered: false), ItemPriceTerm::Yearly), $admin));
        }
        // What only a failure or the scheduler makes, three each, by the parts that record them: the runs of
        // a scheduled job, and the faults of the first plugin with a record.
        $runs = $this->app->make(SchedulerRuns::class);
        $faults = $this->app->make(PluginFaults::class);
        $plugin = array_values(array_filter($this->app->make(PluginRegistry::class)->installed(), static fn (InstalledPlugin $installed): bool => $installed->recordId !== null))[0] ?? null;
        $this->assertNotNull($plugin, 'A plugin has a record.');
        foreach (PluginFaultType::cases() as $type) {
            $this->asSystem(static fn (): bool => $runs->finish($runs->start('everyList.tick'), null));
            $this->asSystem(static fn (): ?string => $faults->record($plugin, 'everyList.call', $type, "The call failed: {$type->value}."));
        }
        // A schedule of a report is made only by a person signed in, which the samples are not: the admin makes three.
        $role = $this->callOperation('GET', '/api/v1/roles?limit=1', headers: $headers)->json('items.0.id');
        foreach (ReportScheduleFrequency::cases() as $frequency) {
            $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => $frequency->value, 'roleId' => $role], [...$headers, 'Idempotency-Key' => bin2hex(random_bytes(16))])->assertStatus(201);
        }

        $broken = [];
        $notWalked = [];
        $walked = 0;
        $walkedLists = [];
        $filled = [];
        $only = array_filter(explode(',', (string) getenv(self::ONLY)));
        foreach ($this->pagedLists() as $template => $operationId) {
            if ($only !== [] && ! in_array($operationId, $only, true)) {
                continue;
            }
            $urls = $this->filled($template, $headers, $filled);
            if ($urls === []) {
                $notWalked[] = "{$operationId}: no record for its path";

                continue;
            }
            $most = null;
            foreach ($urls as $url) {
                $grows = in_array($operationId, self::GROWING, true);
                $as = $headers;
                [$names, $problem, $status, $code] = $this->readWhole($url, $as, $grows);
                if ($status === 403 && preg_match('#/people/([^/]+)/#', $url, $person) === 1) {
                    // A list of a person's own, which an admin is not given, is called as that person.
                    $as = $this->signedInAs(rawurldecode($person[1]));
                    [$names, $problem, $status, $code] = $this->readWhole($url, $as, $grows);
                }
                $count = count($names);
                if ($problem === null && $status === 200 && $count >= self::FEWEST) {
                    // The pager's own list is walked whole, at the small page; every other list steps across one page's end and back.
                    $problem = in_array($operationId, self::PAGERS, true) ? $this->walk($url, $as, $grows)[1] : $this->stepAcross($url, $as, $grows, $names);
                    $walkedLists[] = $operationId;
                }
                if ($problem !== null) {
                    $broken[] = "{$operationId} ({$url}): {$problem}";

                    continue 2;
                }
                if ($status === 200 && $count >= self::FEWEST) {
                    $walked++;
                    $this->measured[$operationId] = $this->statementsOf($url, $as, min($count, self::MOST_MEASURED), self::MEASURED_WITH[$operationId] ?? []);

                    continue 2;
                }
                if ($most === null || $status === 200 && ($most[1] !== 200 || $count > $most[0])) {
                    $most = [$count, $status, $code];
                }
            }
            $tried = count($urls) === 1 ? '' : ' (the most of '.count($urls).' records tried)';
            $notWalked[] = $most[1] !== 200 ? "{$operationId}: answered {$most[1]} {$most[2]}{$tried}" : "{$operationId}: {$most[0]} records{$tried}";
        }

        $this->assertSame([], $broken, "A list cut a page short, gave an item twice, did not end or did not say the total it gave: a filter or a cut is applied after its page is read.\n".implode("\n", $broken));
        $this->assertGreaterThan(0, $walked, 'The walk crossed pages of some lists.');
        $unwalked = array_values(array_diff(array_filter(self::PAGERS, static fn (string $list): bool => $only === [] || in_array($list, $only, true)), $walkedLists));
        $this->assertSame([], $unwalked, 'The list each shared pager is proven on held records enough to be walked whole.');

        return ['notWalked' => $notWalked, 'measured' => $this->measured];
    }

    /**
     * @param  array{notWalked: list<string>, measured: array<string, array{one: int, more: int, size: int, shapes: array<string, array{0: int, 1: string}>}>}  $walk  What the walk found.
     */
    #[Depends('test_every_page_of_every_list_but_its_last_is_full_and_no_item_comes_twice')]
    public function test_a_list_costs_the_same_statements_for_more_rows(array $walk): void
    {
        $grows = [];
        $level = [];
        foreach ($walk['measured'] as $operationId => $measured) {
            $repeating = self::repeating($measured);
            if ($repeating !== [] && ! isset(self::NOT_LEVEL[$operationId])) {
                $shapes = array_map(static fn (string $shape, array $counted): string => "  {$counted[0]} more: {$counted[1]}\n    {$shape}", array_keys($repeating), $repeating);
                $grows[] = "{$operationId}: {$measured['one']} statements for one row, {$measured['more']} for {$measured['size']}; asked again for the rows:\n".implode("\n", $shapes);
            }
            if ($repeating === [] && isset(self::NOT_LEVEL[$operationId])) {
                $level[] = $operationId;
            }
        }
        $this->assertSame([], $grows, "A list reads once for each row it gives: read the fact once for the page.\n".implode("\n", $grows));
        $this->assertSame([], $level, 'A list named as not level is level now: take it out of NOT_LEVEL.');
        if ((string) getenv(self::ONLY) === '') {
            $this->assertSame([], array_values(array_diff(array_keys(self::NOT_LEVEL), array_keys($walk['measured']))), 'Each list named as not level is walked and measured.');
        }
    }

    /**
     * The statements a list asks again for the rows it gives: each shape its larger page asks at least
     * twice more than its page of one, and at least once more for every two rows added. A read of the
     * page's related records that a page of one skips, or asks once more, is not one, and a list whose
     * larger page costs at most {@see ALLOWANCE} statements more than its page of one asks nothing again.
     *
     * @param  array{one: int, more: int, size: int, shapes: array<string, array{0: int, 1: string}>}  $measured  What the list's first page cost.
     * @return array<string, array{0: int, 1: string}> How many more times each such shape was asked, and by whom, by the shape.
     */
    private static function repeating(array $measured): array
    {
        if ($measured['more'] - $measured['one'] <= self::ALLOWANCE) {
            return [];
        }

        return array_filter($measured['shapes'], static fn (array $counted): bool => $counted[0] >= 2 && 2 * $counted[0] >= $measured['size'] - 1);
    }

    /**
     * @param  array{notWalked: list<string>, measured: array<string, mixed>}  $walk  What the walk found.
     */
    #[Depends('test_every_page_of_every_list_but_its_last_is_full_and_no_item_comes_twice')]
    public function test_every_list_held_records_enough_to_be_walked(array $walk): void
    {
        $notWalked = $walk['notWalked'];
        if ($notWalked !== []) {
            $this->markTestSkipped(count($notWalked)." lists were not walked, so their pages are not proven:\n".implode("\n", $notWalked));
        }
        $this->assertSame([], $notWalked);
    }

    /**
     * Read a list whole at the largest page, each page asked for the list's total: every page but the last
     * is full, no item comes twice, and the items read are the total every page says, or, where the list
     * holds more than the most a total counts, more than that most; in a list the walk's own reads add to,
     * at least the first page's total and at most the last's.
     *
     * @param  string  $url  The list's address.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  bool  $grows  Whether the walk's own reads add to the list, so its total may grow between pages; else it holds.
     * @return array{0: list<string>, 1: ?string, 2: int, 3: string} What names each item read, in order; what broke the rule or null; the first page's status; and the code of its refusal.
     */
    private function readWhole(string $url, array $headers, bool $grows): array
    {
        $names = [];
        $seen = [];
        $cursor = null;
        $first = null;
        $total = null;
        $capped = false;
        $filters = $this->requiredQuery($url);
        $largest = $this->largestPage($url);
        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $response = $this->pageAt($url, $filters, $cursor, $headers, $largest);
            $status = $response->getStatusCode();
            if ($page === 1 && $status === 400 && ! isset($filters['from']) && $response->json('error.fields.from') !== null) {
                // A list that asks a span of days or a preset in its place is given the span.
                $filters = [...$filters, ...array_intersect_key(self::values(), ['from' => true, 'until' => true])];
                $page = 0;

                continue;
            }
            $this->assertLessThan(500, $status, "{$url}: ".$response->getContent());
            if ($status !== 200) {
                return [$names, $page === 1 ? null : "read whole, page {$page} answered {$status}", $status, (string) $response->json('error.code')];
            }
            $items = $response->json('items');
            $this->assertIsArray($items, "{$url} answers a list.");
            $next = $response->json('nextCursor');
            $said = [$response->json('totalSize'), $response->json('totalSizeIsMore')];
            // A list past the most a total counts says that most and that it holds more (API-5).
            $capped = $said[1] === true && $said[0] === CursorPager::COUNT_LIMIT;
            if (! is_int($said[0]) || ($said[1] !== false && ! $capped)) {
                return [$names, "read whole, page {$page} did not say the list's total", $status, ''];
            }
            if ($total !== null && ($said[0] < $total || (! $grows && $said[0] !== $total))) {
                return [$names, "read whole, page {$page} said a total of {$said[0]} after {$total}", $status, ''];
            }
            $first ??= $said[0];
            $total = $said[0];
            if (is_string($next) && count($items) !== $largest) {
                return [$names, "read whole, page {$page} held ".count($items).' items and a next cursor', $status, ''];
            }
            foreach (array_map(self::named(...), $items) as $name) {
                if (isset($seen[$name])) {
                    return [$names, "read whole, page {$page} gave {$name} again", $status, ''];
                }
                $seen[$name] = true;
                $names[] = $name;
            }
            if (! is_string($next)) {
                if (count($names) < $first || (count($names) > $total && ! $capped)) {
                    return [$names, "the total said {$first}, then {$total}, and the list held ".count($names), 200, ''];
                }

                return [$names, null, 200, ''];
            }
            $cursor = $next;
        }

        return [$names, 'read whole, the list did not end in '.self::MOST_PAGES.' pages', 200, ''];
    }

    /**
     * Step across the end of a list's first page and back, `limit` 2, each page asked for the list's
     * total: the first page is full, answers a next cursor and no previous one; the page after it holds
     * none of its items, answers a previous cursor, and is full where it answers a next one; the two
     * together are the list's first items as one read at the largest page gives them, so an item the step
     * skips or gives twice at the page's end is found; and the page before the second is the first again,
     * in order, with no previous cursor. Every page says the total the whole read said. In a list the walk's
     * own reads add to, the total may grow, the two pages are a run of the list as it is read again after
     * them, and the first page reached going back may answer a previous cursor to the lines added since.
     *
     * @param  string  $url  The list's address.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  bool  $grows  Whether the walk's own reads add to the list.
     * @param  list<string>  $whole  What names each item of the list, read whole at the largest page.
     * @return ?string What broke the rule, or null.
     */
    private function stepAcross(string $url, array $headers, bool $grows, array $whole): ?string
    {
        $filters = $this->requiredQuery($url);
        $total = null;
        $firstPage = [];
        $cursor = null;
        foreach (['the first page', 'the page after the first', 'going back, the first page'] as $step => $what) {
            $response = $this->pageAt($url, $filters, $cursor, $headers);
            if ($step === 0 && $response->getStatusCode() === 400 && ! isset($filters['from']) && $response->json('error.fields.from') !== null) {
                $filters = [...$filters, ...array_intersect_key(self::values(), ['from' => true, 'until' => true])];
                $response = $this->pageAt($url, $filters, $cursor, $headers);
            }
            if ($response->getStatusCode() !== 200) {
                return "{$what} answered ".$response->getStatusCode();
            }
            $items = $response->json('items');
            $names = is_array($items) ? array_values(array_map(self::named(...), $items)) : [];
            $next = $response->json('nextCursor');
            $previous = $response->json('previousCursor');
            $said = $response->json('totalSize');
            $total ??= count($whole) > CursorPager::COUNT_LIMIT ? CursorPager::COUNT_LIMIT : count($whole);
            if (! is_int($said) || ($grows ? $said < $total : $said !== $total)) {
                return "{$what} said a total of ".json_encode($said)." where the list holds {$total}";
            }
            if ($step === 0 && (count($names) !== self::LIMIT || ! is_string($next) || $previous !== null)) {
                return "{$what} held ".count($names).' items, '.(is_string($next) ? 'a' : 'no').' next cursor and '.($previous === null ? 'no' : 'a').' previous cursor';
            }
            if ($step === 1) {
                $again = array_values(array_intersect($names, $firstPage));
                if ($again !== []) {
                    return "{$what} gave ".implode(', ', $again).' again';
                }
                if (! is_string($previous) || $names === [] || (is_string($next) && count($names) !== self::LIMIT)) {
                    return "{$what} held ".count($names).' items, '.(is_string($next) ? 'a' : 'no').' next cursor and '.(is_string($previous) ? 'a' : 'no').' previous cursor';
                }
                $stepped = [...$firstPage, ...$names];
                $read = $grows ? array_values(array_map(self::named(...), (array) $this->pageAt($url, $filters, null, $headers, $this->largestPage($url))->json('items'))) : $whole;
                $at = array_search($stepped[0], $read, true);
                if ($at === false || ($at !== 0 && ! $grows) || array_slice($read, (int) $at, count($stepped)) !== $stepped) {
                    return 'the first two pages held '.implode(', ', $stepped).' where the list read at once begins '.implode(', ', array_slice($read, 0, count($stepped)));
                }
            }
            if ($step === 2) {
                if ($names !== $firstPage) {
                    return "{$what} held ".implode(', ', $names).' where going forward it held '.implode(', ', $firstPage);
                }
                if (! $grows && $previous !== null) {
                    return "{$what} answered a previous cursor";
                }
            }
            if ($step === 0) {
                $firstPage = $names;
            }
            $cursor = $step === 0 ? $next : $previous;
        }

        return null;
    }

    /**
     * Walk a list from its first page to its last, `limit` 2, each page asked for the list's total, and then
     * back from its last page to its first by each page's `previousCursor`.
     *
     * @param  string  $url  The list's address.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  bool  $grows  Whether the walk's own reads add to the list, so its total may grow between pages; else it holds.
     * @return array{0: int, 1: ?string, 2: int, 3: string} The items walked, what broke the rule or null, the first page's status, and the code of its refusal.
     */
    private function walk(string $url, array $headers, bool $grows = false): array
    {
        $seen = [];
        $cursors = [];
        $cursor = null;
        $first = null;
        $total = null;
        $pages = [];
        $capped = false;
        $filters = $this->requiredQuery($url);
        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $response = $this->pageAt($url, $filters, $cursor, $headers);
            $status = $response->getStatusCode();
            if ($page === 1 && $status === 400 && ! isset($filters['from']) && $response->json('error.fields.from') !== null) {
                // A list that asks a span of days or a preset in its place is given the span.
                $filters = [...$filters, ...array_intersect_key(self::values(), ['from' => true, 'until' => true])];
                $page = 0;

                continue;
            }
            $this->assertLessThan(500, $status, "{$url}: ".$response->getContent());
            if ($status !== 200) {
                return [count($seen), $page === 1 ? null : "page {$page} answered {$status}", $status, (string) $response->json('error.code')];
            }
            $items = $response->json('items');
            $this->assertIsArray($items, "{$url} answers a list.");
            $next = $response->json('nextCursor');
            $previous = $response->json('previousCursor');
            $said = [$response->json('totalSize'), $response->json('totalSizeIsMore')];
            // A list past the most a total counts says that most and that it holds more (API-5).
            $capped = $said[1] === true && $said[0] === CursorPager::COUNT_LIMIT;
            if (! is_int($said[0]) || ($said[1] !== false && ! $capped)) {
                return [count($seen), "page {$page} did not say the list's total", $status, ''];
            }
            if ($total !== null && ($said[0] < $total || (! $grows && $said[0] !== $total))) {
                return [count($seen), "page {$page} said a total of {$said[0]} after {$total}", $status, ''];
            }
            if ($page === 1 ? $previous !== null : ! is_string($previous)) {
                return [count($seen), $page === 1 ? 'the first page answered a previous cursor' : "page {$page} answered no previous cursor", $status, ''];
            }
            $first ??= $said[0];
            $total = $said[0];
            if (is_string($next) && count($items) !== self::LIMIT) {
                return [count($seen), "page {$page} held ".count($items).' items and a next cursor', $status, ''];
            }
            $names = array_values(array_map(self::named(...), $items));
            foreach ($names as $name) {
                if (isset($seen[$name])) {
                    return [count($seen), "page {$page} gave {$name} again", $status, ''];
                }
                $seen[$name] = true;
            }
            $pages[] = ['names' => $names, 'previous' => $previous];
            if (! is_string($next)) {
                if (count($seen) < $first || (count($seen) > $total && ! $capped)) {
                    return [count($seen), "the total said {$first}, then {$total}, and the walk was given ".count($seen), 200, ''];
                }

                return [count($seen), $this->walkBack($url, $filters, $headers, $pages, $total, $grows), 200, ''];
            }
            if (isset($cursors[$next])) {
                return [count($seen), "page {$page} gave a cursor it gave before", $status, ''];
            }
            $cursors[$next] = true;
            $cursor = $next;
        }

        return [count($seen), 'the walk did not end in '.self::MOST_PAGES.' pages', 200, ''];
    }

    /**
     * Walk a list back from its last page to its first by each page's `previousCursor`: each page reached
     * holds the items of the page before it going forward, in order, and says the total; the first page
     * reached answers no `previousCursor`, but in a list the walk's own reads add to.
     *
     * @param  string  $url  The list's address.
     * @param  array<string, string>  $filters  The query the forward walk was given.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<array{names: list<string>, previous: mixed}>  $pages  The pages walked forward: what names each item, and the page's previous cursor.
     * @param  int  $total  The total the last page said.
     * @param  bool  $grows  Whether the walk's own reads add to the list.
     * @return ?string What broke the rule, or null.
     */
    private function walkBack(string $url, array $filters, array $headers, array $pages, int $total, bool $grows): ?string
    {
        $back = $pages[count($pages) - 1]['previous'];
        for ($page = count($pages) - 1; $page >= 1; $page--) {
            if (! is_string($back)) {
                return 'going back, page '.($page + 1).' answered no previous cursor';
            }
            $response = $this->pageAt($url, $filters, $back, $headers);
            if ($response->getStatusCode() !== 200) {
                return "going back, page {$page} answered ".$response->getStatusCode();
            }
            $items = $response->json('items');
            $names = is_array($items) ? array_values(array_map(self::named(...), $items)) : [];
            if ($names !== $pages[$page - 1]['names']) {
                return "going back, page {$page} held ".implode(', ', $names).' where going forward it held '.implode(', ', $pages[$page - 1]['names']);
            }
            $said = $response->json('totalSize');
            if (! is_int($said) || ($grows ? $said < $total : $said !== $total)) {
                return "going back, page {$page} said a total of ".json_encode($said)." after {$total}";
            }
            $back = $response->json('previousCursor');
        }
        if (! $grows && $back !== null) {
            return 'going back, the first page answered a previous cursor';
        }

        return null;
    }

    /**
     * One page of a list, `limit` 2 or the size given, asked for the list's total.
     *
     * @param  string  $url  The list's address.
     * @param  array<string, string>  $filters  The query the list requires.
     * @param  ?string  $cursor  The cursor sent; null for the first page.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  int  $limit  The page's size.
     * @return TestResponse<Response>
     */
    private function pageAt(string $url, array $filters, ?string $cursor, array $headers, int $limit = self::LIMIT): TestResponse
    {
        $query = ['limit' => $limit, 'returnTotalSize' => 'true', ...$filters, ...($cursor === null ? [] : ['cursor' => $cursor])];

        return $this->callOperation('GET', $url.'?'.http_build_query($query), headers: $headers);
    }

    /**
     * What a list's first page costs at one item and at more, over the same records: the statements of each
     * call, counted as the call is answered, and each statement's shape (its values taken out) with the class
     * of the application that asked it, for the shapes the larger page asks more often. Each is called once
     * before it is counted, so what a first call alone reads is not counted.
     *
     * @param  string  $url  The list's address.
     * @param  array<string, string>  $headers  The caller's headers, as the walk called the list.
     * @param  int  $size  The larger page's size.
     * @param  array<string, string>  $with  The query it is measured with beside what it requires.
     * @return array{one: int, more: int, size: int, shapes: array<string, array{0: int, 1: string}>} The statements at one item and at `size`, and each shape asked more often at `size`, with how many more times and the class that asked it.
     */
    private function statementsOf(string $url, array $headers, int $size, array $with = []): array
    {
        $filters = [...$this->requiredQuery($url), ...$with];
        $server = $this->transformHeadersToServerVars($headers);
        $read = function (int $limit) use ($url, &$filters, $server): void {
            $response = $this->call('GET', $url.'?'.http_build_query(['limit' => $limit, ...$filters]), [], [], [], $server);
            if ($response->getStatusCode() === 400 && ! isset($filters['from']) && $response->json('error.fields.from') !== null) {
                $filters = [...$filters, ...array_intersect_key(self::values(), ['from' => true, 'until' => true])];
                $response = $this->call('GET', $url.'?'.http_build_query(['limit' => $limit, ...$filters]), [], [], [], $server);
            }
            $this->assertSame(200, $response->getStatusCode(), "{$url}: ".$response->getContent());
        };
        $counted = [];
        foreach ([1, $size] as $limit) {
            $read($limit);
            $this->recorded = [];
            $read($limit);
            // The listener has added to it while the list was read.
            $counted[$limit] = $this->recorded ?? [];
            $this->recorded = null;
        }
        $shapes = [];
        foreach ([1 => -1, $size => 1] as $limit => $sign) {
            foreach ($counted[$limit] as [$shape, $asker]) {
                // A shape is counted for each class that asks it, so one asked by several is named by each.
                $key = explode(' < ', $asker)[0].' '.$shape;
                $shapes[$key] ??= [0, $asker];
                $shapes[$key][0] += $sign;
            }
        }
        $shapes = array_filter($shapes, static fn (array $shape): bool => $shape[0] > 0);
        uasort($shapes, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return ['one' => count($counted[1]), 'more' => count($counted[$size]), 'size' => $size, 'shapes' => $shapes];
    }

    /**
     * Count each statement while {@see $recorded} is a list, by its shape and the class that asked it.
     */
    private function listenForStatements(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if ($this->recorded !== null) {
                $this->recorded[] = [self::shape($query->sql), self::asker()];
            }
        });
    }

    /**
     * A statement's shape: its text with its values taken out and a list of values written as one.
     *
     * @param  string  $sql  The statement.
     */
    private static function shape(string $sql): string
    {
        $shape = (string) preg_replace(["/'(?:[^']|'')*'/", '/\b\d+\b/', '/\?(?:\s*,\s*\?)+/', '/\s+/'], ["'?'", '?', '?…', ' '], $sql);

        return mb_strimwidth($shape, 0, 400, '…');
    }

    /**
     * The classes and methods of the application that asked a statement, nearest first, at most
     * {@see ASKERS}: those on the stack outside the models and the parts that run statements for others.
     */
    private static function asker(): string
    {
        $askers = [];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80) as $frame) {
            $class = $frame['class'] ?? '';
            if (str_starts_with($class, 'App\\') && ! str_starts_with($class, 'App\\Models\\') && ! str_starts_with($class, 'App\\Support\\Database\\') && $class !== RequestMemo::class) {
                $askers[] = $class.'::'.$frame['function'];
            }
        }

        return implode(' < ', array_slice(array_values(array_unique($askers)), 0, self::ASKERS));
    }

    /**
     * What names an item: its id or its key, or else all of it but its tag.
     *
     * @param  array<string, mixed>|scalar|null  $item  The item, decoded: a record, or a plain value.
     */
    private static function named(mixed $item): string
    {
        if (is_array($item)) {
            foreach (['id', 'key'] as $field) {
                if (is_string($item[$field] ?? null)) {
                    return $item[$field];
                }
            }
            unset($item[RecordTag::FIELD]);
        }

        return (string) json_encode($item);
    }

    /**
     * Every paged list of the contract: a read that takes `limit`, by its path template.
     *
     * @return array<string, string> The operation's id, by the path template.
     */
    private function pagedLists(): array
    {
        $lists = [];
        foreach (is_array($this->contract['paths'] ?? null) ? $this->contract['paths'] : [] as $template => $item) {
            $read = is_array($item) && is_array($item['get'] ?? null) ? $item['get'] : null;
            if ($read !== null && in_array('limit', $this->queryParameters($read, false), true)) {
                $lists[(string) $template] = (string) $read['operationId'];
            }
        }
        ksort($lists);
        $this->assertNotEmpty($lists, 'The contract has paged lists.');

        return $lists;
    }

    /**
     * The names of a read's query parameters, or only those it requires.
     *
     * @param  array<string, mixed>  $read  The read's entry in the contract.
     * @param  bool  $required  Only those it requires.
     * @return list<string>
     */
    private function queryParameters(array $read, bool $required): array
    {
        $names = [];
        foreach (is_array($read['parameters'] ?? null) ? $read['parameters'] : [] as $parameter) {
            if (is_array($parameter) && is_string($parameter['$ref'] ?? null)) {
                $parameter = $this->contract['components']['parameters'][substr($parameter['$ref'], strlen('#/components/parameters/'))] ?? null;
            }
            if (is_array($parameter) && ($parameter['in'] ?? null) === 'query' && (! $required || ($parameter['required'] ?? false) === true)) {
                $names[] = (string) $parameter['name'];
            }
        }

        return $names;
    }

    /**
     * The values of the query parameters the read at an address requires, from {@see values()}.
     *
     * @param  string  $url  The address, its path filled.
     * @return array<string, string>
     */
    private function requiredQuery(string $url): array
    {
        $values = self::values();
        $query = [];
        foreach ($this->contract['paths'] as $template => $item) {
            $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote((string) $template, '#')).'$#';
            if (is_array($item['get'] ?? null) && preg_match($pattern, $url) === 1) {
                foreach ($this->queryParameters($item['get'], true) as $name) {
                    $this->assertArrayHasKey($name, $values, "{$url} requires {$name}, which the walk gives no value.");
                    $query[$name] = $values[$name];
                }
            }
        }

        return $query;
    }

    /**
     * The largest page the read at an address offers: its `limit`'s most, as the contract says it.
     *
     * @param  string  $url  The address, its path filled.
     */
    private function largestPage(string $url): int
    {
        foreach ($this->contract['paths'] as $template => $item) {
            $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote((string) $template, '#')).'$#';
            if (! is_array($item['get'] ?? null) || preg_match($pattern, $url) !== 1) {
                continue;
            }
            foreach (is_array($item['get']['parameters'] ?? null) ? $item['get']['parameters'] : [] as $parameter) {
                if (is_array($parameter) && is_string($parameter['$ref'] ?? null)) {
                    $parameter = $this->contract['components']['parameters'][substr($parameter['$ref'], strlen('#/components/parameters/'))] ?? null;
                }
                if (is_array($parameter) && ($parameter['name'] ?? null) === 'limit' && is_int($parameter['schema']['maximum'] ?? null)) {
                    return $parameter['schema']['maximum'];
                }
            }
        }

        return PageRequest::MAXIMUM_LIMIT;
    }

    /**
     * The query parameters the read at an address offers.
     *
     * @param  string  $url  The address, its path filled.
     * @return list<string>
     */
    private function offered(string $url): array
    {
        $names = [];
        foreach ($this->contract['paths'] as $template => $item) {
            $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote((string) $template, '#')).'$#';
            if (is_array($item['get'] ?? null) && preg_match($pattern, $url) === 1) {
                $names = [...$names, ...$this->queryParameters($item['get'], false)];
            }
        }

        return $names;
    }

    /**
     * The values the walk gives a filter a list requires: the sample family's name for a search, and four
     * weeks either side of today for a span of days.
     *
     * @return array<string, string>
     */
    private static function values(): array
    {
        return ['search' => SampleSetWords::FAMILY_NAME, 'from' => now()->subWeeks(4)->toDateString(), 'until' => now()->addWeeks(4)->toDateString()];
    }

    /**
     * The addresses a path template can be read at: itself where it has no parameter, and, for its last
     * parameter, the id or key of each of the first rows of the list at the path before it, at most
     * {@see CANDIDATES}, in that list's order: a key is the row's
     * `key`, or the field named by the last word of the parameter, so `{searchGroupKey}` is a row's `group`.
     *
     * @param  string  $template  The path template.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  array<string, list<string>>  $filled  The addresses each template was filled with so far.
     * @return list<string>
     *
     * @param-out array<string, list<string>> $filled
     */
    private function filled(string $template, array $headers, array &$filled): array
    {
        if (isset($filled[$template])) {
            return $filled[$template];
        }
        if (preg_match('#^(.*)/\{([A-Za-z]+)\}(.*)$#', $template, $parts) !== 1) {
            return $filled[$template] = [$template];
        }
        [, $before, $parameter, $after] = $parts;
        // The records that hold the most of what the list shows are tried first.
        $urls = [];
        if (isset(self::RANKED[$template])) {
            foreach (DB::select(self::RANKED[$template].' ORDER BY count(*) DESC, 1 LIMIT '.self::RANKED_TRIED) as $row) {
                $urls[] = $before.'/'.rawurlencode((string) $row->public_id).$after;
            }
        }
        // A list of a person's records is tried next for the sample admin, whose own records the walk makes.
        if ($parameter === 'personId' && $before === '/api/v1/people' && ! in_array($before.'/'.rawurlencode($this->adminId).$after, $urls, true)) {
            $urls[] = $before.'/'.rawurlencode($this->adminId).$after;
        }
        foreach ($this->filled($before, $headers, $filled) as $list) {
            // A read that offers no `limit`, such as the search's groups, is read as it is.
            $query = [...(in_array('limit', $this->offered($list), true) ? ['limit' => self::CANDIDATES] : []), ...$this->requiredQuery($list)];
            $response = $this->call('GET', $list.'?'.http_build_query($query), [], [], [], $this->transformHeadersToServerVars($headers));
            $rows = $response->getStatusCode() === 200 ? $response->json('items') : null;
            foreach (is_array($rows) ? $rows : [] as $row) {
                $value = is_array($row) ? ($row[$parameter] ?? (str_ends_with($parameter, 'Id') ? ($row['id'] ?? null) : ($row['key'] ?? $row[self::lastWord($parameter)] ?? null))) : null;
                if (is_string($value) && count($urls) < self::CANDIDATES && ! in_array($list.'/'.rawurlencode($value).$after, $urls, true)) {
                    $urls[] = $list.'/'.rawurlencode($value).$after;
                }
            }
        }

        return $filled[$template] = $urls;
    }

    /**
     * The last word of a parameter's name before its `Key`, as a field's name: `group` of `searchGroupKey`.
     *
     * @param  string  $parameter  The parameter's name.
     */
    private static function lastWord(string $parameter): string
    {
        return preg_match('/([A-Z]?[a-z]+)Key$/', $parameter, $word) === 1 ? lcfirst($word[1]) : $parameter;
    }

    /**
     * The headers of a sample person signed in, made once.
     *
     * @param  string  $personId  The person's public id.
     * @return array<string, string>
     */
    private function signedInAs(string $personId): array
    {
        if (! isset($this->people[$personId])) {
            $person = (new Person)->newQuery()->where('public_id', $personId)->firstOrFail();
            $callers = $this->app->make(CallerFixture::class);
            $this->people[$personId] = $this->asSystem(static fn (): array => $callers->signedIn($person))['headers'];
        }

        return $this->people[$personId];
    }

    /**
     * Load the whole sample set a development site loads, with the development plugins listed as a
     * developer's machine lists them, so the set makes what a payment plugin reports (charges, disputes, a
     * payment held, saved cards): the world the permission tests ask in.
     */
    private function loadWorld(): void
    {
        $development = [base_path(IntegrationsServiceProvider::DEVELOPMENT_PLUGINS)];
        $this->app->instance(PluginFolders::class, new PluginFolders([base_path('plugins'), ...$development], $this->app->make(LoggerInterface::class), $development));
        foreach ([PluginRegistry::class, PaymentMethods::class, Charger::class] as $part) {
            $this->app->forgetInstance($part);
        }
        $counts = $this->asSystem(fn (): array => $this->app->make(SampleSetLoader::class)->load(SampleSize::whole()));
        $troubles = [];
        foreach ($counts as $count) {
            $troubles = [...$troubles, ...$count->troubles];
        }
        $this->assertSame([], $troubles, 'The sample set loads whole.');
    }

    /**
     * Bind the search engine's fake in memory, as the search part's own tests do, so the samples can be
     * written to it and searched.
     */
    private function bindSearchEngine(): void
    {
        $state = new FakeSearchEngineState;
        $this->app->instance(FakeSearchEngineState::class, $state);
        $this->app->instance(SearchEngine::class, new GuardedSearchEngine(new FakeSearchEngine($state), $this->app->make(LoggerInterface::class)));
        foreach ($this->app->make('router')->getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }

    /**
     * Run something as the system acting at a developer's request.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
