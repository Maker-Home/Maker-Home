<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\SessionTermsAnswers;
use Tests\Support\CalendarAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * The base of the admin session screens' tests: answers of the sessions operations as the contract
 * describes them, built from the test's clock and never from a fixed date, under placeholder names. The
 * organization's zone is not UTC, so a time read or shown in UTC is told apart.
 */
abstract class SessionsScreenTestCase extends AdminScreenTestCase
{
    /** The organization's time zone in these tests. */
    protected const string ZONE = 'America/New_York';

    /** The session most tests read. */
    protected const string EVENT = 'EventEventEventEvent01';

    /** An area. */
    protected const string AREA = 'AreaAreaAreaAreaArea01';

    /** A category. */
    protected const string CATEGORY = 'CategoryCategoryCate01';

    /** A program. */
    protected const string PROGRAM = 'ProgramProgramProgramCo01';

    /** The Event program every session of an event in these tests is of, as the fixtures name it. */
    public const string EVENT_PROGRAM = 'EventProgramEventProgr01';

    /** The session's version tag as {@see managed()} answers it, which its forms carry. */
    protected const string EVENT_TAG = '"r651ecfa386656a77dbb83b11590b8f72"';

    /** The version tag a form of a row carries where a test sends the form without drawing its page first. */
    protected const string ROW_TAG = '"r0a0b0c0d0e0f00112233445566778899"';

    /**
     * The clock stands still through each test, since a test builds its answers and what it expects to
     * see from the clock more than once, and a page shows a moment to the minute: read a second apart
     * across the turn of a minute, the two would not agree. The program's instructors, which a session's
     * page reads for its Instructors card, are none unless a test says otherwise, the roster types are
     * the two the server declares, nobody has scanned a pass for the session, and no place to post sessions
     * to is set up. The page is its form, so it reads the lists its fields choose from: no category, no
     * program and no area unless a test says otherwise, and the class's program as {@see program()} answers it;
     * and nobody is registered, waiting or holding a seat.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->scriptPageReads();
    }

    /**
     * Script the reads a session's page makes that a test does not script itself: the check-in tablets, the
     * program's instructors, the roster types, the access log, the places to post to, the lists its fields
     * choose from, the class's program, the areas and tools a registration may open, the Store items and the
     * tax table a session chooses from, and its registrations, waiting list and seats held, each empty
     * but the program.
     */
    protected function scriptPageReads(): void
    {
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/checkInTablets', 200, ['items' => []]);
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM.'/instructors', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/rosterTypes', 200, self::rosterTypes());
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/accessRecords', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessionPublishers', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(self::PROGRAM, 'Sample program'));
        $this->api->fallback('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"rfe452de2bc4faf77bb325d952db42ba3"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->fallback('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"r56e218e2e6646dbd88ca61b4f3cba5c1"', ...self::program(self::EVENT_PROGRAM, 'Open evening'), 'type' => 'event']);
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessionAreas', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/registrations', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/purchases', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT.'/waitlistEntries', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/areas', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/tools', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/taxTable', 200, ['etag' => '"r73e8661eea2183031dfa7df421bf88ec"', 'classes' => [], 'lineTypes' => []]);
    }

    /**
     * The page is drawn as the kit's walk draws it, the reads it makes that the test does not script
     * scripted as {@see scriptPageReads()} does before each drawing. A page that is its form draws Discard
     * only for a person who may change a field of it, since it applies once a field changes: it is left out
     * with the fields, not for want of a permission.
     *
     * @param  string  $url  The page's address.
     * @param  list<PermissionKey>  $viewPermissions  The permissions that open the page.
     * @param  \Closure(): void  $script  Scripts the API's answers for one drawing of the page.
     * @param  list<string>  $leftOutWithTheirRecord  The `data-testid`s of the controls left out with their record or field.
     */
    #[\Override]
    protected function assertControlsDisabledNotLeftOut(string $url, array $viewPermissions, \Closure $script, array $leftOutWithTheirRecord = []): void
    {
        parent::assertControlsDisabledNotLeftOut($url, $viewPermissions, function () use ($script): void {
            $this->scriptPageReads();
            $script();
        }, [...$leftOutWithTheirRecord, 'discard', 'discardItem']);
    }

    /**
     * The roster types as listRosterTypes answers them: the two the server declares, in its order.
     *
     * @return array<string, mixed>
     */
    public static function rosterTypes(): array
    {
        return ['items' => [['key' => 'onboarding', 'etag' => '"rebcc87298ef8044f4d1e600bd01ae3a7"', 'name' => 'Onboarding'], ['key' => 'standard', 'etag' => '"rce7e7949b30e8171e86b11c749a00645"', 'name' => 'Standard roster']]];
    }

    /**
     * Sign a person in who holds these permissions, in the organization's zone.
     *
     * @param  PermissionKey  ...$permissions  What they may do.
     */
    protected function holding(PermissionKey ...$permissions): void
    {
        $this->signInHolding(array_map(static fn (PermissionKey $permission): string => $permission->value, array_values($permissions)), self::ZONE);
    }

    /**
     * A moment as the API writes it, some time from now.
     *
     * @param  string  $relative  How far from now, as PHP reads it (`+2 days`).
     */
    public static function at(string $relative): string
    {
        return CarbonImmutable::now('UTC')->modify($relative)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * A moment as every page shows it: in the organization's zone, with the zone named, worked out here
     * with PHP's own clock arithmetic and never with the frontend's helper.
     *
     * @param  string  $moment  The moment as the API writes it.
     */
    protected static function shown(string $moment): string
    {
        return (new \DateTimeImmutable($moment))->setTimezone(new \DateTimeZone(self::ZONE))->format('j M Y, H:i T');
    }

    /**
     * A moment as a date-and-time field holds it, in the organization's zone.
     *
     * @param  string  $moment  The moment as the API writes it.
     */
    protected static function typed(string $moment): string
    {
        return (new \DateTimeImmutable($moment))->setTimezone(new \DateTimeZone(self::ZONE))->format('Y-m-d\TH:i');
    }

    /**
     * A session as readSession answers an admin who reads every session: by default a draft class for everyone
     * of a program, in an area, two days from now, where people register here, with both
     * prices, and the facts that manage it.
     *
     * @param  array<string, mixed>  $managed  The facts that manage it to put in place of the defaults.
     * @param  array<string, mixed>  $session  Its other fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    public static function managed(array $managed = [], array $session = []): array
    {
        return [
            ...self::calendarEvent($session),
            'etag' => self::EVENT_TAG,
            'state' => 'draft',
            'private' => ($managed['state'] ?? null) === 'private',
            'onlineLink' => null,
            'recordedAt' => null,
            'createdAt' => self::at('-1 day'),
            'publishedAt' => null,
            'firstOfRunId' => null,
            'runEndsOn' => null,
            'recurrence' => null,
            'waitlistModeOwn' => false,
            'instructorsNotCertified' => [],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            ...$managed,
        ];
    }

    /**
     * The session's one Edit as the browser sends it with nothing changed, for a class as {@see managed()}
     * answers it: its facts as drawn, its start and end as drawn with its areas, its place in Area one, and
     * beside them the values they were drawn with, the session's tag and the idempotency key its repeat is
     * sent with.
     *
     * @param  array<string, mixed>  $session  The session as readSession answered it.
     * @return array<string, mixed>
     */
    protected static function unchangedEdit(array $session): array
    {
        $details = ['title' => 'Safety class one', 'description' => "A first line.\nA second line.", 'categoryIds' => self::CATEGORY, 'programId' => self::PROGRAM,
            'private' => '0', 'registration' => 'here', 'agreementsAsked' => '1', 'note' => ''];
        $areas = array_map(static fn (array $area): array => ['areaId' => $area['area']['id'], 'startsAt' => $area['startsAt'] === null ? '' : self::typed($area['startsAt']), 'endsAt' => $area['endsAt'] === null ? '' : self::typed($area['endsAt'])], $session['areas'] ?? []);
        $signature = implode(';', array_map(static fn (array $area): string => $area['areaId'].'|'.$area['startsAt'].'|'.$area['endsAt'], $areas));
        $place = ['type' => 'area', 'onlineLink' => '', 'words' => ''];

        return [...$details, 'categoryIds' => [self::CATEGORY], 'type' => 'class', 'etag' => $session['etag'], 'idempotencyKey' => '0123456789abcdef0123456789abcdef',
            'startsAt' => self::typed($session['startsAt']), 'endsAt' => self::typed($session['endsAt']), 'shownStartsAt' => $session['startsAt'], 'shownEndsAt' => $session['endsAt'],
            'areas' => $areas, 'place' => $place, 'drawn' => [...$details, 'place' => $place, 'areas' => $signature]];
    }

    /**
     * A new session's start as the API is sent it: three days from now at 18:00 in UTC, a whole minute, so the
     * time typed reads back to the same moment.
     */
    protected static function newStart(): string
    {
        return CarbonImmutable::now('UTC')->modify('+3 days')->setTime(18, 0)->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * A new session's Starts as its form sends it ({@see newStart()}), typed where the organization is.
     *
     * @return array{startsAt: string}
     */
    protected static function startTyped(): array
    {
        return ['startsAt' => self::typed(self::newStart())];
    }

    /**
     * The calendar part's times, started an hour ago, so attendance can be submitted now.
     *
     * @return array{startsAt: string, endsAt: string, startsOn: string}
     */
    public static function started(): array
    {
        $starts = self::at('-1 hour');

        return ['startsAt' => $starts, 'endsAt' => self::at('+1 hour'), 'startsOn' => substr($starts, 0, 10)];
    }

    /**
     * A session's calendar part.
     *
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    public static function calendarEvent(array $fields = []): array
    {
        $starts = self::at('+2 days');
        $ends = self::at('+2 days +2 hours');

        $session = [
            'id' => self::EVENT,
            'etag' => '"r8a1b52a83fedf694f8ff3e0f632184b5"',
            'title' => 'Safety class one',
            'description' => "A first line.\nA second line.",
            'type' => 'class',
            'program' => ['id' => self::PROGRAM, 'etag' => '"r790f81cb0d82701fbc0cd4cc9c51482d"', 'name' => 'Sample program'],
            'categories' => [['id' => self::CATEGORY, 'etag' => '"rf023864607d53f00340f6bac6272fba5"', 'name' => 'Sample category']],
            'audience' => 'everyone',
            'place' => ['type' => 'area', 'area' => ['id' => self::AREA, 'etag' => '"r37ab5827fbdb4e7a55fa4aff249edb3b"', 'name' => 'Area one'], 'address' => null, 'words' => null],
            'startsAt' => $starts,
            'endsAt' => $ends,
            'startsOn' => substr($starts, 0, 10),
            'areas' => [self::wholeAreaIn()],
            'registration' => 'here',
            'seats' => ['limit' => 6, 'left' => 6, 'status' => 'many', 'waitlistOpen' => false, 'reservedForWaitlistUntil' => null],
            'pricingLevels' => PricingLevelAnswers::one(['amount' => 2000, 'currency' => 'USD'], ['amount' => 3500, 'currency' => 'USD'], null),
            'priceFor' => 'nonmember',
            'asks' => [['type' => 'agreements', 'words' => 'You sign the liability waiver.']],
            'ageLines' => [['fromAge' => 0, 'untilAge' => 18, 'line' => 'withGuardian'], ['fromAge' => 18, 'untilAge' => null, 'line' => 'alone']],
            'agreementsAsked' => true,
            'whole' => true,
            'over' => false,
            'move' => null,
            'cancellation' => null,
            'yours' => null,
            ...$fields,
        ];
        // What applies is worked out from what it states, the settings as they start where it states none, as the server answers it.
        if (! array_key_exists('effectiveTerms', $session)) {
            $session['effectiveTerms'] = SessionTermsAnswers::inForce($session);
        }

        return CalendarAnswers::given($session);
    }

    /**
     * The session's one area, Area one, held for the whole session, as the session's whole answer gives it (EVT-25).
     *
     * @return array{area: array{id: string, etag: string, name: string}, startsAt: null, endsAt: null}
     */
    public static function wholeAreaIn(): array
    {
        return ['area' => ['id' => self::AREA, 'etag' => '"r37ab5827fbdb4e7a55fa4aff249edb3b"', 'name' => 'Area one'], 'startsAt' => null, 'endsAt' => null];
    }

    /**
     * An area as listSessionAreas answers it: its id and its name alone.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array{id: string, name: string}
     */
    protected static function area(string $id, string $name): array
    {
        return ['id' => $id, 'etag' => '"rf371eb1b77066eaae54a8f29a4c8ff01"', 'name' => $name];
    }

    /**
     * A program as listPrograms answers it.
     *
     * @param  string  $id  Its id.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    protected static function program(string $id, string $name): array
    {
        return [
            'id' => $id,
            'etag' => '"rf371eb1b77066eaae54a8f29a4c8ff01"', 'name' => $name, 'description' => '', 'pricingLevels' => PricingLevelAnswers::one(['amount' => 2000, 'currency' => 'USD'], ['amount' => 3500, 'currency' => 'USD'], null), 'lengthSeconds' => 7200, 'seats' => 6,
            'categories' => [], 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => [['fromAge' => 0, 'untilAge' => null, 'line' => 'alone']]],
            'access' => ['areas' => [], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []],
            'descriptionText' => '', 'type' => 'class', 'agreementsAsked' => true, 'registration' => 'here', 'effectiveTerms' => ['registrationClosesHoursBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelHoursBefore' => 24, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false], 'sessionReviewPictures' => [], 'grantedCertifications' => [], 'refreshedCertifications' => [], 'requiredCertifications' => [], 'rosterType' => 'standard', 'rosterTypeDeclared' => true, 'itemIds' => [], 'rosterScope' => 'registered', 'instructorEditableFields' => [], 'documents' => [], 'needsMoreInstructors' => false, 'createdAt' => self::at('-30 days'), 'updatedAt' => self::at('-30 days'),
        ];
    }

    /**
     * Script the three lists a form chooses from, one area, one category and one program each, and the
     * program, a class's and an event's, as readProgram answers it, which a class's form reads its prices and seats from.
     */
    protected function scriptChoices(): void
    {
        $this->api->fallback('GET', '/api/v1/programs/'.self::PROGRAM, 200, self::program(self::PROGRAM, 'Sample program'));
        $this->api->fallback('GET', '/api/v1/sessionAreas', 200, A::list([self::area(self::AREA, 'Area one')]));
        $this->api->fallback('GET', '/api/v1/categories', 200, A::list([['id' => self::CATEGORY, 'etag' => '"rf023864607d53f00340f6bac6272fba5"', 'name' => 'Sample category', 'comingSessionCount' => 0]]));
        $this->api->fallback('GET', '/api/v1/programs', 200, A::list([self::program(self::PROGRAM, 'Sample program')]));
    }

    /**
     * A refusal as the API answers it, with a developer's message no page shows.
     *
     * @param  string  $code  Its code.
     * @param  string  $message  The sentence for the person.
     * @param  array<string, string>  $fields  The fields at fault.
     * @return array<string, mixed>
     */
    protected static function refused(string $code, string $message, array $fields = []): array
    {
        return ['error' => ['code' => $code, 'message' => $message, 'devMessage' => 'A developer\'s message the page never shows.', 'fields' => $fields === [] ? new \stdClass : $fields]];
    }

    /**
     * A local time the clocks skip in the organization's zone, as a date-and-time field sends it: half
     * an hour into the next hour the clocks go forward, found from the zone's own changes from now on.
     */
    protected static function skipped(): string
    {
        $zone = new \DateTimeZone(self::ZONE);
        $now = time();
        foreach ($zone->getTransitions($now, $now + 400 * 86400) ?: [] as $index => $transition) {
            if ($index > 0 && $transition['isdst'] === true) {
                return gmdate('Y-m-d\TH:i', $transition['ts'] + $transition['offset'] - 3600 + 1800);
            }
        }
        self::fail('The zone changes its clocks within a year.');
    }

    /**
     * What the session's Edit sends as a page draws it: every field of the form that is not disabled, a box
     * or a choice only where it is checked, a select's chosen option and a text area's text, read from the
     * page as the browser reads it. A repeater's template holds no field the form sends.
     *
     * @param  string  $html  The page.
     * @return array<string, mixed>
     */
    protected static function editAsDrawn(string $html): array
    {
        $form = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('form[data-testid="eventFactsForm"]');
        self::assertNotNull($form, 'The page draws the form.');
        $pairs = [];
        foreach ($form->querySelectorAll('input, select, textarea') as $field) {
            $type = $field->getAttribute('type') ?? 'text';
            if (! $field->hasAttribute('name') || $field->hasAttribute('disabled') || $field->closest('fieldset[disabled]') !== null || $field->closest('template') !== null
                || in_array($type, ['file', 'submit'], true) || (in_array($type, ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked'))) {
                continue;
            }
            $value = match ($field->tagName) {
                'TEXTAREA' => (string) $field->textContent,
                'SELECT' => (string) (($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? ''),
                default => (string) ($field->getAttribute('value') ?? ''),
            };
            $pairs[] = rawurlencode((string) $field->getAttribute('name')).'='.rawurlencode($value);
        }
        parse_str(implode('&', $pairs), $fields);

        /** @var array<string, mixed> $fields Each field by its name, nested as PHP reads a form. */
        return $fields;
    }
}
