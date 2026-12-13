<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\PluginSettings;
use App\Enums\Integrations\ImportType;
use App\Support\Imports\ImportFields;
use App\Support\Refusal;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\WildApricot\AccountApi;
use Plugins\WildApricot\WildApricotImportSource;
use Tests\Support\Integrations\MemoryPluginStore;
use Tests\Support\MemoryLogger;

/**
 * The account's events as the import's records of events (docs/design.md MIG-6), the account scripted by
 * {@see RecordedAccount}: every event as an outline from the account's list, held to its count; an event
 * in full by its id, with its meetings, its description as Markdown of a document's subset, its seat limit,
 * its prices from its tickets, its host as an instructor and its registrations with their guests; nothing
 * of a ticket's code or of a registration's form, invoice or memo; and an event whose registrations never
 * agree with their count left out of the run, which goes on.
 */
final class WildApricotEventsTest extends TestCase
{
    private RecordedAccount $account;

    private SteppingClock $clock;

    /** The account's time zone, as its offset gives it. */
    private \DateTimeZone $zone;

    /** The plugin's log. */
    private MemoryLogger $log;

    /**
     * The faked account, with no event yet.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->account = new RecordedAccount;
        $this->log = new MemoryLogger;
        $this->zone = new \DateTimeZone(sprintf('-%02d:00', intdiv(-RecordedAccount::UTC_OFFSET_MINUTES, 60)));
    }

    /**
     * Every event past and coming is given as an outline held to its count and read again where it differs.
     */
    public function test_every_event_past_and_coming_is_given_as_an_outline_held_to_its_count_and_read_again_where_it_differs(): void
    {
        for ($id = 1; $id <= 130; $id++) {
            $this->account->holdEvent($this->event(1000 + $id, $id - 65));
        }
        $added = false;
        $this->account->beforeAnswer = function (Request $request) use (&$added): void {
            if (! $added && str_contains($request->url(), '/events?') && str_contains(urldecode($request->url()), '$skip=100')) {
                // An event added between two pages of the list shifts one already read onto the next.
                $this->account->holdEvent($this->event(999, 3));
                $added = true;
            }
        };

        $outlines = $this->readAll(new ImportRequest(ImportType::Events, outline: true));

        $this->assertCount(131, $outlines, 'Every event, past and coming, with the one added, read again.');
        $past = $this->recordOf($outlines, '1001');
        $this->assertSame([
            ImportFields::TITLE => 'Sample event 1001',
            ImportFields::STARTS_AT => $this->at(-64, 18),
            ImportFields::ENDS_AT => $this->at(-64, 20),
            ImportFields::AUDIENCE => ImportFields::AUDIENCE_EVERYONE,
            ImportFields::PLACE => 'Sample room',
            ImportFields::tagField(0) => 'sample',
            ImportFields::REGISTRATION_COUNT => 5,
            ImportFields::CHECKED_IN_COUNT => 2,
        ], $past->fields, 'An outline carries no description, meeting, price or registration.');
        $this->assertNull($past->changedAt);
        $counts = array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), '/events?') && str_contains($request->url(), 'count=true'));
        $this->assertCount(3, $counts, 'Counted before, after, and after the second read.');
        $this->assertSame([], $this->detailRequests(), 'Nothing is read for each event.');
    }

    /**
     * A day with no time is the whole day in the offset it carries and an empty end gives none.
     */
    public function test_a_day_with_no_time_is_the_whole_day_in_the_offset_it_carries_and_an_empty_end_gives_none(): void
    {
        // A day in daylight time, an hour off the account's one fixed offset, as the account writes it.
        $summer = new \DateTimeZone('-04:00');
        $day = $this->clock->now()->setTimezone($summer)->modify('+4 days')->setTime(0, 0);
        $this->account->holdEvent($this->event(11, 4, [
            'StartDate' => $day->format('Y-m-d\TH:i:sP'),
            'StartTimeSpecified' => false,
            'EndDate' => $day->modify('+1 day')->format('Y-m-d\TH:i:sP'),
            'EndTimeSpecified' => false,
        ]));
        $this->account->holdEvent($this->event(12, 5, ['EndDate' => '', 'EndTimeSpecified' => false]));

        $outlines = $this->readAll(new ImportRequest(ImportType::Events, outline: true));

        $whole = $this->recordOf($outlines, '11')->fields;
        $this->assertSame([$day->format('Y-m-d\TH:i:sP'), $day->modify('+2 days')->format('Y-m-d\TH:i:sP')], [$whole[ImportFields::STARTS_AT], $whole[ImportFields::ENDS_AT]], 'From the start of its first day to the start of the day after its last, in its own offset.');
        $this->assertArrayNotHasKey(ImportFields::ENDS_AT, $this->recordOf($outlines, '12')->fields);
    }

    /**
     * An event for admins alone gives admins and one for some levels members.
     */
    public function test_an_event_for_admins_alone_gives_admins_and_one_for_some_levels_members(): void
    {
        $this->account->holdEvent($this->event(21, 3, ['AccessLevel' => 'AdminOnly']));
        $this->account->holdEvent($this->event(22, 3, ['AccessLevel' => 'Restricted']));

        $outlines = $this->readAll(new ImportRequest(ImportType::Events, outline: true));

        $this->assertSame(ImportFields::AUDIENCE_ADMINS, $this->recordOf($outlines, '21')->fields[ImportFields::AUDIENCE]);
        $this->assertSame(ImportFields::AUDIENCE_MEMBERS, $this->recordOf($outlines, '22')->fields[ImportFields::AUDIENCE]);
    }

    /**
     * An event in full gives its sessions, its description as Markdown of a document's subset, and its seat limit.
     */
    public function test_an_event_in_full_gives_its_sessions_its_description_as_markdown_and_its_seat_limit(): void
    {
        $first = $this->clock->now()->setTimezone($this->zone)->modify('+8 days')->setTime(18, 0);
        $this->account->holdEvent($this->event(31, 8, [
            'RegistrationsLimit' => 0,
            'Sessions' => [
                ['Id' => 1, 'Title' => 'One', 'StartDate' => $first->format('Y-m-d\TH:i:sP'), 'StartTimeSpecified' => true, 'EndDate' => $first->modify('+2 hours')->format('Y-m-d\TH:i:sP'), 'EndTimeSpecified' => true],
                ['Id' => 2, 'Title' => 'Two', 'StartDate' => $first->modify('+7 days')->format('Y-m-d\TH:i:sP'), 'StartTimeSpecified' => true, 'EndDate' => $first->modify('+7 days +2 hours')->format('Y-m-d\TH:i:sP'), 'EndTimeSpecified' => true],
            ],
            'Details' => [
                'DescriptionHtml' => '<h2>Build a lamp</h2><p>Bring&nbsp;wire &amp; a <b>plug</b>.<br>Wear shoes.</p><p></p><p></p><ul><li>Pliers</li><li>Solder</li></ul><p>See <a href="https://example.org/lamp">the plan</a> and <a href="/local">this</a>.<img src="https://example.org/x.png"></p><script>alert(1)</script>',
                'RegistrationTypes' => [
                    RecordedAccount::ticket(1, 'Everyone', 20.0, ['MaximumRegistrantsCount' => 6]),
                    RecordedAccount::ticket(2, 'MembersOnly', 10.0, ['MaximumRegistrantsCount' => 4]),
                    RecordedAccount::ticket(3, 'CodeRequired', 0.0, ['MaximumRegistrantsCount' => 1]),
                    RecordedAccount::ticket(4, 'Everyone', 5.0, ['IsEnabled' => false]),
                ],
            ],
        ]));
        $this->account->holdEvent($this->event(32, 9, ['RegistrationsLimit' => 12, 'Details' => ['RegistrationTypes' => [RecordedAccount::ticket(1, 'Everyone', 20.0, ['MaximumRegistrantsCount' => 6])]]]));
        $this->account->holdEvent($this->event(33, 9, ['Details' => ['RegistrationTypes' => [RecordedAccount::ticket(1, 'Everyone', 20.0, ['MaximumRegistrantsCount' => 6]), RecordedAccount::ticket(2, 'MembersOnly', 10.0)]]]));

        $events = $this->readAll(new ImportRequest(ImportType::Events, onlyRecords: ['31', '32', '33']));

        $fields = $this->recordOf($events, '31')->fields;
        $this->assertSame([
            $first->format('Y-m-d\TH:i:sP'), $first->modify('+2 hours')->format('Y-m-d\TH:i:sP'),
            $first->modify('+7 days')->format('Y-m-d\TH:i:sP'), $first->modify('+7 days +2 hours')->format('Y-m-d\TH:i:sP'),
        ], [
            $fields[ImportFields::meetingField(0, ImportFields::STARTS_AT)], $fields[ImportFields::meetingField(0, ImportFields::ENDS_AT)],
            $fields[ImportFields::meetingField(1, ImportFields::STARTS_AT)], $fields[ImportFields::meetingField(1, ImportFields::ENDS_AT)],
        ]);
        $this->assertArrayNotHasKey(ImportFields::meetingField(2, ImportFields::STARTS_AT), $fields);
        $this->assertSame("## Build a lamp\n\nBring wire & a **plug**.\\\nWear shoes.\n\n- Pliers\n- Solder\n\nSee [the plan](https://example.org/lamp) and this.", $fields[ImportFields::DESCRIPTION], 'The heading, the bold, the line break, the list and the link stand; the relative link keeps its words, and the picture and the script are dropped.');
        $this->assertSame(10, $fields[ImportFields::SEAT_LIMIT], 'The tickets\' limits, the host\'s and a disabled one left out.');
        $this->assertSame(12, $this->recordOf($events, '32')->fields[ImportFields::SEAT_LIMIT], 'The event\'s own limit.');
        $this->assertArrayNotHasKey(ImportFields::SEAT_LIMIT, $this->recordOf($events, '33')->fields, 'Not every ticket states a limit.');
        $one = $this->recordOf($events, '32')->fields;
        $this->assertSame([$one[ImportFields::STARTS_AT], $one[ImportFields::ENDS_AT]], [$one[ImportFields::meetingField(0, ImportFields::STARTS_AT)], $one[ImportFields::meetingField(0, ImportFields::ENDS_AT)]], 'An event with no session meets once, at its own times.');
    }

    /**
     * The prices are the lowest ticket of each availability and none from the hosts ticket alone.
     */
    public function test_the_prices_are_the_lowest_ticket_of_each_availability_and_none_from_the_hosts_ticket_alone(): void
    {
        $this->account->holdEvent($this->event(41, 5, ['Details' => ['RegistrationTypes' => [
            RecordedAccount::ticket(1, 'Everyone', 25.0), RecordedAccount::ticket(2, 'Everyone', 18.5),
            RecordedAccount::ticket(3, 'MembersOnly', 12.0), RecordedAccount::ticket(4, 'MembersOnly', 9.99),
            RecordedAccount::ticket(5, 'CodeRequired', 0.0),
        ]]]));
        $this->account->holdEvent($this->event(42, 5, ['Details' => ['RegistrationTypes' => [RecordedAccount::ticket(1, 'MembersOnly', 15.0)]]]));
        $this->account->holdEvent($this->event(43, 5, ['Details' => ['RegistrationTypes' => [RecordedAccount::ticket(1, 'Everyone', 30.0)]]]));
        $this->account->holdEvent($this->event(44, 5, ['Details' => ['RegistrationTypes' => [RecordedAccount::ticket(1, 'CodeRequired', 0.0)]]]));

        $events = $this->readAll(new ImportRequest(ImportType::Events, onlyRecords: ['41', '42', '43', '44']));

        $prices = fn (string $id): array => array_intersect_key($this->recordOf($events, $id)->fields, array_flip([ImportFields::MEMBER_PRICE, ImportFields::NONMEMBER_PRICE, ImportFields::AUDIENCE]));
        $this->assertSame([ImportFields::AUDIENCE => 'everyone', ImportFields::NONMEMBER_PRICE => 1850, ImportFields::MEMBER_PRICE => 999], $prices('41'));
        $this->assertSame([ImportFields::AUDIENCE => 'members', ImportFields::MEMBER_PRICE => 1500], $prices('42'), 'A members\' ticket alone: for members, at no nonmember\'s price.');
        $this->assertSame([ImportFields::AUDIENCE => 'everyone', ImportFields::NONMEMBER_PRICE => 3000, ImportFields::MEMBER_PRICE => 3000], $prices('43'), 'A member may take the ticket open to everyone.');
        $this->assertArrayNotHasKey(ImportFields::MEMBER_PRICE, $prices('44'));
        $this->assertArrayNotHasKey(ImportFields::NONMEMBER_PRICE, $prices('44'));
    }

    /**
     * The hosts registration gives an instructor and no registration and the others each give one.
     */
    public function test_the_hosts_registration_gives_an_instructor_and_no_registration_and_the_others_each_give_one(): void
    {
        $types = ['RegistrationTypes' => [RecordedAccount::ticket(1, 'Everyone', 10.0), RecordedAccount::ticket(9, 'CodeRequired', 0.0)]];
        $this->account->holdEvent(
            $this->event(51, 6, ['Details' => $types]),
            RecordedAccount::registration(501, 51, 801, 9),
            RecordedAccount::registration(502, 51, 802, 9, 'Canceled'),
            RecordedAccount::registration(503, 51, 803, 1, 'Paid', ['GuestRegistrationsSummary' => ['NumberOfGuests' => 2, 'NumberOfGuestsCheckedIn' => 0, 'GuestRegistrations' => []]]),
            RecordedAccount::registration(504, 51, 804, 1, 'Free', ['GuestRegistrationsSummary' => ['NumberOfGuests' => 0, 'NumberOfGuestsCheckedIn' => 0, 'GuestRegistrations' => [['Id' => 505, 'Url' => 'https://api.wildapricot.org/v2.3/sample/505']]]]),
            RecordedAccount::registration(505, 51, 804, 1, 'Free', ['IsGuestRegistration' => true, 'ParentRegistration' => ['Id' => 504, 'Url' => 'https://api.wildapricot.org/v2.3/sample/504']]),
            RecordedAccount::registration(506, 51, 806, 1, 'OnWaitlist'),
            RecordedAccount::registration(507, 51, 807, 1, 'Canceled'),
            RecordedAccount::registration(508, 51, 808, 1, 'Paid', ['GuestRegistrationsSummary' => ['NumberOfGuests' => null, 'NumberOfGuestsCheckedIn' => 0, 'GuestRegistrations' => null]]),
            RecordedAccount::registration(509, 51, 808, 1, 'Free', ['IsGuestRegistration' => true, 'ParentRegistration' => ['Id' => 508, 'Url' => 'https://api.wildapricot.org/v2.3/sample/508']]),
            RecordedAccount::registration(510, 51, 808, 1, 'Free', ['IsGuestRegistration' => true, 'ParentRegistration' => ['Id' => 508, 'Url' => 'https://api.wildapricot.org/v2.3/sample/508']]),
        );

        $fields = $this->recordOf($this->readAll(new ImportRequest(ImportType::Events, onlyRecords: ['51'])), '51')->fields;

        $this->assertSame('801', $fields[ImportFields::instructorField(0)]);
        $this->assertArrayNotHasKey(ImportFields::instructorField(1), $fields, 'A host\'s canceled registration names nobody.');
        $registrations = [];
        for ($index = 0; array_key_exists(ImportFields::registrationField($index, ImportFields::REGISTRATION_ID), $fields); $index++) {
            $registrations[] = array_map(static fn (string $name): mixed => $fields[ImportFields::registrationField($index, $name)] ?? null, ImportFields::EVENT_REGISTRATIONS);
        }
        $this->assertSame([
            ['503', '803', 2, false],
            ['504', '804', 1, false],
            ['507', '807', 0, true],
            ['508', '808', 2, false],
        ], $registrations, 'The host\'s, a guest\'s own and a waiting one give none; guests by the summary\'s number, its list or the guests\' own rows, each counted once; a canceled one is canceled.');
        $all = json_encode($fields, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(RecordedAccount::REGISTRATION_CODE, $all, 'No registration code.');
        $this->assertStringNotContainsString(RecordedAccount::REGISTRATION_WORDS, $all, 'No form field and no memo.');
        $this->assertStringNotContainsString('invoices', $all, 'No invoice.');
        foreach ($this->account->requests() as $request) {
            if (str_contains($request->url(), '/eventregistrations')) {
                $this->assertStringContainsString('includeDetails=true', $request->url(), 'The guests are given only with the details.');
                $this->assertStringContainsString('includeWaitlist=false', $request->url());
            }
        }
    }

    /**
     * No page of events makes more than its calls.
     */
    public function test_no_page_of_events_makes_more_than_its_calls(): void
    {
        $ids = [];
        for ($id = 1; $id <= 30; $id++) {
            $this->account->holdEvent($this->event(600 + $id, $id), RecordedAccount::registration(6000 + $id, 600 + $id, 801, 1));
            $ids[] = (string) (600 + $id);
        }
        $added = false;
        $this->account->beforeAnswer = function (Request $request) use (&$added): void {
            if (! $added && str_contains($request->url(), 'eventId=605') && ! str_contains($request->url(), 'count=true')) {
                $added = true;
                // A registration made between the count and the list: the list is read again.
                $this->account->addRegistration(605, RecordedAccount::registration(9000 + count($this->account->requests()), 605, 802, 1));
            }
        };

        foreach ([new ImportRequest(ImportType::Events, onlyRecords: $ids), new ImportRequest(ImportType::Events)] as $first) {
            $source = $this->source();
            $request = $first;
            $read = [];
            do {
                $before = $this->callsMade();
                $page = $source->fetch($request);
                $this->assertInstanceOf(ImportPage::class, $page, $page instanceof Refusal ? $page->message : '');
                $this->assertLessThanOrEqual(WildApricotImportSource::CALLS_PER_PAGE, $this->callsMade() - $before, 'Besides a token, a page makes at most twenty calls.');
                $read = [...$read, ...array_map(static fn (ImportedRecord $record): string => $record->externalId, $page->records)];
                $request = new ImportRequest(ImportType::Events, $page->nextCursor);
            } while ($page->nextCursor !== null);

            $this->assertEqualsCanonicalizing($ids, $read);
        }
    }

    /**
     * An event whose registrations never agree with their count is not answered and the others are.
     */
    public function test_an_event_whose_registrations_never_agree_with_their_count_is_not_answered_and_the_others_are(): void
    {
        $this->account->holdEvent($this->event(71, 4), RecordedAccount::registration(701, 71, 801, 1));
        $this->account->holdEvent($this->event(72, 5), RecordedAccount::registration(702, 72, 802, 1));
        $this->account->beforeAnswer = function (Request $request): void {
            if (str_contains($request->url(), 'eventId=71') && ! str_contains($request->url(), 'count=true')) {
                $this->account->addRegistration(71, RecordedAccount::registration(7000 + count($this->account->requests()), 71, 802, 1));
            }
        };

        $events = $this->readAll(new ImportRequest(ImportType::Events, onlyRecords: ['71', '72']));

        $this->assertSame(['72'], array_map(static fn (ImportedRecord $record): string => $record->externalId, $events), 'The event that never agrees is left for a later run.');
        $warnings = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
        $this->assertCount(1, $warnings, 'Logged once.');
        $this->assertSame(['eventId' => 71], $warnings[0]['context'], 'With its id and no more.');
    }

    /**
     * An event held some days from now, at six in the evening for two hours in the account's zone, with
     * five registered and two checked in, and `$more` over that.
     *
     * @param  int  $id  Its id.
     * @param  int  $days  How many days from now; negative for the past.
     * @param  array<string, mixed>  $more  Its other properties.
     * @return array<string, mixed>
     */
    private function event(int $id, int $days, array $more = []): array
    {
        return RecordedAccount::event($id, "Sample event {$id}", $this->at($days, 18), $this->at($days, 20), [
            'ConfirmedRegistrationsCount' => 4,
            'PendingRegistrationsCount' => 1,
            'CheckedInAttendeesNumber' => 2,
            ...$more,
        ]);
    }

    /**
     * A moment some days from now, at an hour in the account's zone, as an event's moment is given.
     *
     * @param  int  $days  How many days from now.
     * @param  int  $hour  The hour.
     */
    private function at(int $days, int $hour): string
    {
        return $this->clock->now()->setTimezone($this->zone)->modify("{$days} days")->setTime($hour, 0)->format('Y-m-d\TH:i:sP');
    }

    /**
     * Every record a read gives, to its end.
     *
     * @param  ImportRequest  $first  The first page's request.
     * @return list<ImportedRecord>
     */
    private function readAll(ImportRequest $first): array
    {
        $source = $this->source();
        $records = [];
        $request = $first;
        $pages = 0;
        do {
            $page = $source->fetch($request);
            $this->assertInstanceOf(ImportPage::class, $page, $page instanceof Refusal ? $page->message : '');
            $records = [...$records, ...$page->records];
            $request = new ImportRequest(ImportType::Events, $page->nextCursor, outline: $first->outline);
            $pages++;
        } while ($page->nextCursor !== null && $pages < 1000);

        $unique = [];
        foreach ($records as $record) {
            $unique[$record->externalId] ??= $record;
        }

        return array_values($unique);
    }

    /**
     * The one record read with an id.
     *
     * @param  list<ImportedRecord>  $records  The records.
     * @param  string  $externalId  The id.
     */
    private function recordOf(array $records, string $externalId): ImportedRecord
    {
        $found = array_values(array_filter($records, static fn (ImportedRecord $record): bool => $record->externalId === $externalId));
        $this->assertCount(1, $found, "Event {$externalId} is read once.");

        return $found[0];
    }

    /**
     * The requests for an event by its id or for its registrations.
     *
     * @return list<Request>
     */
    private function detailRequests(): array
    {
        return array_values(array_filter($this->account->requests(), static fn (Request $request): bool => preg_match('#/(events/\d+|eventregistrations)$#', (string) parse_url($request->url(), PHP_URL_PATH)) === 1));
    }

    /**
     * How many calls were made to the account, its tokens left out.
     */
    private function callsMade(): int
    {
        return count(array_filter($this->account->requests(), static fn (Request $request): bool => $request->url() !== AccountApi::TOKEN_URL));
    }

    /**
     * The source over the faked account, with its key and the map of the plugin's test.
     */
    private function source(): WildApricotImportSource
    {
        return new WildApricotImportSource(
            new PluginContext('WildApricot', new PluginSettings(['apiKey' => RecordedAccount::KEY, 'fieldMap' => WildApricotImportSourceTest::FIELD_MAP]), new MemoryPluginStore),
            new AccountApi($this->account->http, $this->clock, new RecordedPause($this->clock)),
            $this->log,
        );
    }
}
