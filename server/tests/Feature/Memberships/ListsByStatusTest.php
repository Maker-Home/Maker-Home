<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Http\Requests\People\ListPeopleRequest;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipStatusService;
use App\Services\Memberships\StatusCandidates;
use App\Support\ActedBy;
use App\Support\Memberships\GraceExtensionSettings;
use App\Support\Memberships\NewMembership;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The lists kept to one standing (docs/design.md MEM-6, API-5, SEC-48): `listPeople` and `listMemberships`
 * asked for each standing give exactly the people and the memberships the one function that decides
 * standing keeps, in the list's order, on a roll larger than a page and larger than the thousand rows the
 * lists once read at most, and every page but the last is full. The roll holds a member in grace only by an
 * admin's extension, past the longest grace of every plan, and members whose spans a correction ended
 * earlier, in good standing and in grace. A list by standing costs a fixed number of statements for every
 * {@see StatusCandidates::BATCH} candidates.
 *
 * A roll of over a thousand is made by copying memberships the fixtures made, with their spans, a row at a
 * time in SQL, since a thousand made through the services would take minutes; the copies are deleted when
 * the test ends, so the other tests of the run read the roll they would have read. Its tests take seconds
 * and are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow --filter ListsByStatusTest`.
 */
final class ListsByStatusTest extends MembershipsTestCase
{
    /** What a caller who lists people by standing holds. */
    private const array LISTS = [Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView];

    /** The size of a page the lists are read by, which ends no standing's list on a page boundary. */
    private const int LIMIT = 97;

    /** @var list<int> The row keys of the people copied, to delete when the test ends. */
    private array $copiedPeople = [];

    #[\Override]
    protected function tearDown(): void
    {
        $this->app->make(MigrationWindow::class)->during(function (): void {
            foreach (array_chunk($this->copiedPeople, 500) as $people) {
                $memberships = DB::table('memberships')->whereIn('person_id', $people)->pluck('id')->all();
                DB::table('membership_periods')->whereIn('membership_id', $memberships)->delete();
                DB::table('memberships')->whereIn('id', $memberships)->delete();
                DB::table('people')->whereIn('id', $people)->delete();
            }
        });
        $this->copiedPeople = [];
        parent::tearDown();
    }

    #[Group('slow')]
    public function test_people_and_memberships_by_each_standing_are_those_the_standing_function_keeps_on_full_pages(): void
    {
        $word = 'Roll'.bin2hex(random_bytes(4));
        $plan = $this->fixture->plan();
        $extended = $this->inGraceOnlyByAnExtension($word, $plan);
        $this->roll($word, $plan);
        $correctedGood = $this->corrected($word, $plan, 10);
        $correctedGrace = $this->corrected($word, $plan, -3);
        [, $as] = $this->signedIn(self::LISTS);
        $people = array_values($this->stored(Person::class)->where('display_name', 'like', "%{$word}%")->orderBy('display_name')->orderBy('id')->get()->all());
        $memberships = array_values($this->stored(Membership::class)->where('plan_id', $plan->id)->orderByDesc('id')->get()->all());
        $this->assertGreaterThan(1000, count($people), 'The roll is larger than the most the lists once read.');
        $this->assertGreaterThan(1000, count($memberships));
        $personStatuses = $this->getPeopleStatuses($people);
        $membershipStatuses = $this->app->make(MembershipStatusService::class)->getMembershipStatusesAt($memberships, $this->app->make(MembershipDays::class)->now());
        $this->assertSame([MembershipStatus::Grace, MembershipStatus::Good, MembershipStatus::Grace], [$membershipStatuses[$extended->id], $membershipStatuses[$correctedGood->id], $membershipStatuses[$correctedGrace->id]], 'In grace by the extension alone; good to the corrected day; in grace from the corrected day.');
        $this->assertSame([MembershipStatus::Grace, MembershipStatus::Good, MembershipStatus::Grace], [$personStatuses[$extended->person_id], $personStatuses[$correctedGood->person_id], $personStatuses[$correctedGrace->person_id]]);

        foreach (MembershipStatus::cases() as $status) {
            $expected = [];
            foreach ($people as $person) {
                if (($personStatuses[$person->id] ?? null) === $status) {
                    $expected[] = $person->public_id;
                }
            }
            [$found, $sizes] = $this->walk('/api/v1/people?search='.urlencode($word).'&status='.$status->value, $as);
            $this->assertNotSame([], $expected, "Someone of the roll is {$status->value}.");
            $this->assertSame($expected, $found, "The people {$status->value}, in name order.");
            $this->assertFullPages($sizes, "People {$status->value}.");

            $expected = [];
            foreach ($memberships as $membership) {
                if ($membershipStatuses[$membership->id] === $status) {
                    $expected[] = $membership->public_id;
                }
            }
            [$found, $sizes] = $this->walk('/api/v1/memberships?planId='.$plan->public_id.'&status='.$status->value, $as);
            $this->assertNotSame([], $expected, "A membership of the roll is {$status->value}.");
            $this->assertSame($expected, $found, "The memberships {$status->value}, the newest first.");
            $this->assertFullPages($sizes, "Memberships {$status->value}.");
        }
    }

    #[Group('slow')]
    public function test_a_list_by_standing_costs_a_fixed_number_of_statements_for_every_batch_of_candidates(): void
    {
        [, $as] = $this->signedIn(self::LISTS);
        $plan = $this->fixture->plan();
        $template = $this->fixture->inGoodStanding($plan);
        $small = 'Few'.bin2hex(random_bytes(4));
        $large = 'Many'.bin2hex(random_bytes(4));
        $this->copies($template, $small, 200);
        $this->copies($template, $large, 200 + 2 * StatusCandidates::BATCH);

        $few = $this->statementsOf('/api/v1/people?limit=50&status=good&search='.$small, $as);
        $many = $this->statementsOf('/api/v1/people?limit=50&status=good&search='.$large, $as);

        $this->assertLessThanOrEqual($few + 2 * StatusCandidates::BATCH_STATEMENTS, $many, 'Two batches more cost at most their statements.');
        $this->assertGreaterThan($few, $many, 'Each batch is read.');
    }

    /**
     * Call an operation, as the base class does, forgetting the list of people's form request after it.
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
        $this->app->forgetInstance(ListPeopleRequest::class);

        return $response;
    }

    /**
     * A roll of over a thousand people named with a word, on a plan: in good standing, in grace, lapsed,
     * pending and ended, of no membership, a household a membership covers, and some suspended.
     *
     * @param  string  $word  The word every name holds.
     * @param  Plan  $plan  The plan of every membership of one person in it.
     */
    private function roll(string $word, Plan $plan): void
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $pending = $memberships->create(new NewMembership($this->people->person(), $plan));
        $this->assertInstanceOf(Membership::class, $pending);
        $this->copies($this->fixture->inGoodStanding($plan), $word, 300);
        $this->copies($this->fixture->inGrace($plan), $word, 250);
        $this->copies($this->fixture->lapsed($plan), $word, 240);
        $this->copies($pending, $word, 120);
        $this->copies($this->fixture->inGoodStanding($plan), $word, 110, $this->fixture->day(-5));
        $this->copies(null, $word, 100);
        $family = $this->fixture->family();
        $this->app->make(MigrationWindow::class)->during(static function () use ($family, $word): void {
            foreach ([$family['payer'], $family['adult'], $family['minor']] as $index => $person) {
                DB::table('people')->where('id', $person->id)->update(['display_name' => "{$word} household {$index}"]);
            }
        });
        for ($index = 0; $index < 5; $index++) {
            $suspended = $this->people->person(name: "{$word} suspended {$index}");
            $this->fixture->inGoodStanding($plan, $suspended);
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($suspended, 'Sample suspension.', ActedBy::person($this->people->person(50))));
        }
    }

    /**
     * A membership on a plan held in grace by an admin's extension alone: paid through a day inside the
     * plan's grace when it was extended, and then the clock is moved past the longest grace of every plan
     * and every history, so its span is not paid late enough for any plan's grace and only the extension
     * keeps it in grace. The holder is named with a word.
     *
     * @param  string  $word  The word the holder's name holds.
     * @param  Plan  $plan  The plan.
     */
    private function inGraceOnlyByAnExtension(string $word, Plan $plan): Membership
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($this->people->person(name: "{$word} extended"), $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day(-33), $this->fixture->day(-3), MembershipWriter::Payment));
        $longest = (int) DB::scalar('select (greatest(coalesce((select max(grace_period_seconds) from plans), 0), coalesce((select max(grace_period_seconds) from plan_grace_periods), 0)) + 86399) / 86400');
        $moved = $longest + 2;
        $this->assertLessThanOrEqual(GraceExtensionSettings::DEFAULT_MOST_DAYS, $moved + 5, 'The extension reaches past the longest grace.');
        $extension = $this->app->make(GraceExtensionWriter::class)->extend($membership, ActedBy::person($this->people->person(50)), $this->fixture->day($moved + 5), 'A hardship.');
        $this->assertInstanceOf(GraceExtension::class, $extension);
        $this->travel($moved)->days();

        return $membership;
    }

    /**
     * A membership on a plan billed by the import source, paid from ten days ago to thirty days on, whose
     * span a correction ends on a day earlier. The holder is named with a word.
     *
     * @param  string  $word  The word the holder's name holds.
     * @param  Plan  $plan  The plan.
     * @param  int  $through  The corrected last paid day, in days from today.
     */
    private function corrected(string $word, Plan $plan, int $through): Membership
    {
        $holder = $this->people->person(name: "{$word} corrected {$through}");

        return $this->actors->actingAs(self::importActor(), function () use ($holder, $plan, $through): Membership {
            $memberships = $this->app->make(MembershipRepository::class);
            $membership = $memberships->create(new NewMembership($holder, $plan, billedBy: MembershipBiller::ImportSource));
            $this->assertInstanceOf(Membership::class, $membership);
            $period = $memberships->recordPeriod($membership, $this->fixture->day(-10), $this->fixture->day(30), MembershipWriter::Import);
            $this->assertInstanceOf(MembershipPeriod::class, $period);
            $this->assertInstanceOf(MembershipPeriodCorrection::class, $memberships->correctPeriod($period, $this->fixture->day($through), MembershipWriter::Import));

            return $membership;
        });
    }

    /**
     * Copies of a membership of one person, each held by a new person of its own named with a word and a
     * number, with copies of its spans; or new people alone.
     *
     * @param  ?Membership  $template  The membership copied; null for people of no membership.
     * @param  string  $word  The word every name holds.
     * @param  int  $count  How many.
     * @param  ?string  $endsOn  The day each copy ends, `Y-m-d`; the template's where null.
     */
    private function copies(?Membership $template, string $word, int $count, ?string $endsOn = null): void
    {
        $this->app->make(MigrationWindow::class)->during(function () use ($template, $word, $count, $endsOn): void {
            $this->copiesUnaudited($template, $word, $count, $endsOn);
        });
    }

    /**
     * What {@see copies()} writes, as rows the audit trail does not see, since they are deleted when the
     * test ends.
     *
     * @param  ?Membership  $template  The membership copied; null for people of no membership.
     * @param  string  $word  The word every name holds.
     * @param  int  $count  How many.
     * @param  ?string  $endsOn  The day each copy ends, `Y-m-d`; the template's where null.
     */
    private function copiesUnaudited(?Membership $template, string $word, int $count, ?string $endsOn): void
    {
        $first = count($this->copiedPeople) + 1;
        $made = array_map(static fn (\stdClass $row): int => (int) $row->id, DB::select(<<<'SQL'
            insert into people (public_id, display_name, legal_name, use_gravatar, created_at, updated_at)
            select given.public_id, ? || ' ' || lpad((? + given.at - 1)::text, 5, '0'), ? || ' ' || lpad((? + given.at - 1)::text, 5, '0'), false, now(), now()
            from unnest(?::text[]) with ordinality as given(public_id, at)
            order by given.at
            returning id
            SQL, [$word, $first, $word, $first, self::publicIds($count)]));
        $this->copiedPeople = array_values([...$this->copiedPeople, ...$made]);
        if ($template === null) {
            return;
        }
        $spans = $this->stored(MembershipPeriod::class)->where('membership_id', $template->id)->count();
        DB::statement(<<<'SQL'
            with held as (
                insert into memberships (public_id, person_id, plan_id, payer_person_id, billed_by, ends_on, canceled_at, biller_since, created_at, updated_at)
                select made.public_id, made.id, template.plan_id, made.id, template.billed_by, coalesce(?::date, template.ends_on), template.canceled_at, template.biller_since, now(), now()
                from unnest(?::bigint[], ?::text[]) as made(id, public_id) cross join memberships template
                where template.id = ?
                returning id
            )
            insert into membership_periods (public_id, membership_id, starts_on, paid_through, recorded_by, created_at, updated_at)
            select (?::text[])[row_number() over ()], held.id, span.starts_on, span.paid_through, span.recorded_by, now(), now()
            from held cross join membership_periods span
            where span.membership_id = ?
            SQL, [$endsOn, '{'.implode(',', $made).'}', self::publicIds(count($made)), $template->id, self::publicIds(count($made) * $spans), $template->id]);
    }

    /**
     * Public ids for rows written in SQL, each as the system draws one (PublicId::LENGTH characters, never a
     * reserved one), as a PostgreSQL array of text.
     *
     * @param  int  $count  How many.
     */
    private static function publicIds(int $count): string
    {
        $ids = [];
        for ($made = 0; $made < $count; $made++) {
            $ids[] = PublicId::fromStream(random_bytes(...))->value;
        }

        return '{'.implode(',', $ids).'}';
    }

    /**
     * Where each of some people stands now, by the one function, a batch at a time.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, ?MembershipStatus> By the people's row keys.
     */
    private function getPeopleStatuses(array $people): array
    {
        $statuses = [];
        foreach (array_chunk($people, 200) as $chunk) {
            $statuses += $this->app->make(MembershipStatuses::class)->getStatusesNow($chunk);
        }

        return $statuses;
    }

    /**
     * Every page of a list, read to its end.
     *
     * @param  string  $path  The list's path and query.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array{0: list<string>, 1: list<int>} The ids in the list's order, and how many each page held.
     */
    private function walk(string $path, array $as): array
    {
        $found = [];
        $sizes = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $path.'&limit='.self::LIMIT.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $ids = array_values(array_map(static fn (mixed $item): string => is_array($item) ? (string) $item['id'] : '', (array) $page->json('items')));
            $found = [...$found, ...$ids];
            $sizes[] = count($ids);
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return [$found, $sizes];
    }

    /**
     * Every page but the last is full.
     *
     * @param  list<int>  $sizes  How many each page held.
     * @param  string  $message  What is read.
     */
    private function assertFullPages(array $sizes, string $message): void
    {
        array_pop($sizes);
        $this->assertSame(array_fill(0, count($sizes), self::LIMIT), $sizes, $message);
    }

    /**
     * How many statements one call runs.
     *
     * @param  string  $path  The path and query.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function statementsOf(string $path, array $as): int
    {
        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $before = $statements;
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonCount(50, 'items');

        return $statements - $before;
    }
}
