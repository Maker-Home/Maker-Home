<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Support\Admin\IncludeStatus;
use App\Support\Admin\PersonSections;
use App\Support\Kit\NoPermission;
use Tests\Support\Admin\PersonPageAnswers;
use Tests\Support\PricingLevelAnswers;

/**
 * The Registrations section of a person's page as an admin reads it (docs/design.md ADM-2, EVT-7, EVT-8,
 * EVT-21, R582): the person's registrations, the newest first, ten at a time, and under them the No-shows
 * card. Each card is read only where the caller may see it, and the section says the caller may not open
 * it where they may see neither. The No-shows card's acts come back to it (NoShowsScreensTest).
 */
final class PersonRegistrationsSectionTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string EVENT = 'EventEventEventEvent01';

    public function test_the_section_stands_between_access_and_messages(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/eventRegistrations', 200, self::page([]));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['>Access<', 'href="#registrations"', '>Events', '>Messages<', 'data-testid="sectionAccess"', 'data-testid="sectionRegistrations"', 'data-testid="sectionMessages"'], false);
    }

    public function test_the_permission_to_read_blocks_alone_opens_the_section(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/noShows', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $section = PersonPageAnswers::section((string) $this->get(self::PAGE)->assertOk()->getContent(), PersonSections::REGISTRATIONS);

        $this->assertStringContainsString('data-testid="personNoShows"', $section);
        $this->assertStringNotContainsString('data-testid="noPermission"', $section);
    }

    public function test_the_section_draws_the_registrations_and_no_shows_that_come_with_the_person(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/eventRegistrations', 200, self::page([
            self::registration('RegRegRegRegRegRegReg1', 'Laser basics', ['completedAt' => self::at('-1 hour'), 'attendance' => 'attended', 'guestCount' => 2]),
            self::registration('RegRegRegRegRegRegReg2', 'Welding basics', ['attendance' => 'attended', 'notCompletedAt' => self::at('-1 hour'), 'completionNote' => 'Left before the hands-on part.']),
            self::registration('RegRegRegRegRegRegReg3', 'Wood shop', ['attendance' => 'noShow']),
            self::registration('RegRegRegRegRegRegReg4', 'Open house', ['state' => 'awaitingPayment', 'confirmedAt' => null, 'eventStartsAt' => self::at('+3 days')]),
            self::registration('RegRegRegRegRegRegReg5', 'Soldering', ['state' => 'canceled', 'canceledAt' => self::at('-3 days')]),
        ]));
        $this->api->respond('GET', self::PERSON.'/noShows', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $page = $this->get(self::PAGE)->assertOk();
        $html = (string) $page->getContent();

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/eventRegistrations'), 'The first page comes with the person, in the list\'s own order, the newest first.');
        $this->assertStringContainsString('eventRegistrations,noShows', $this->api->callsTo('GET', self::PERSON)[0]['query']['include']);
        $page->assertSeeInOrder(['data-testid="sectionRegistrations"', 'data-testid="registrations"', 'Event', 'Starts', 'Registered', 'Status', 'Attendance',
            'Laser basics', '+2 guests', 'Confirmed', 'Completed',
            'Welding basics', 'Confirmed', 'Did not complete', 'Left before the hands-on part.',
            'Wood shop', 'Confirmed', 'No-show',
            'Open house', '<time', 'Awaiting payment',
            'Soldering', 'Canceled', '<time',
            'data-testid="personNoShows"', 'None'], false);
        $page->assertSee('href="http://localhost/admin/events/'.self::EVENT.'">Laser basics</a>', false);
        $this->assertSame(1, substr_count($html, 'data-testid="registrationGuests"'), 'A registration with no guests says nothing of them.');
        $this->assertMatchesRegularExpression('#Soldering.*data-testid="registrationAttendance"[^>]*>\s*</td>\s*</tr>\s*</tbody>#s', $html, 'A canceled registration has no attendance.');
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
        self::assertNothingInline($page);
    }

    public function test_no_registrations_say_so(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/eventRegistrations', 200, self::page([]));

        $this->get(self::PAGE)->assertOk()->assertSee('No registrations.');
    }

    public function test_the_no_shows_card_is_left_out_without_the_permission_to_read_blocks(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/eventRegistrations', 200, self::page([]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="registrations"', false)->assertDontSee('data-testid="personNoShows"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrationBlocks'));
    }

    public function test_the_registrations_card_is_left_out_without_the_permission_to_read_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/noShows', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="personNoShows"', false)->assertDontSee('data-testid="registrations"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/eventRegistrations'));
    }

    public function test_the_section_says_so_for_an_admin_with_neither_permission_and_reads_nothing_of_it(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));

        $section = PersonPageAnswers::section((string) $this->get(self::PAGE)->assertOk()->getContent(), PersonSections::REGISTRATIONS);

        $this->assertStringContainsString('>Events</h2>', $section);
        $this->assertStringContainsString('data-testid="noPermission">', $section);
        $this->assertStringContainsString(NoPermission::WORDS, $section);
        $this->assertStringNotContainsString('data-testid="registrations"', $section);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/eventRegistrations'));
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/noShows'));
    }

    public function test_each_card_says_the_total_its_include_counts(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/eventRegistrations', 200, ['totalSize' => 31, 'totalSizeIsMore' => false] + self::page([self::registration('RegRegRegRegRegRegReg1', 'Laser basics')], 'registrationsTwo'));
        $this->api->respond('GET', self::PERSON.'/noShows', 200, ['totalSize' => 3, 'totalSizeIsMore' => false] + self::page([self::noShow()]));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['data-testid="registrations"', '31 total', 'data-testid="personNoShows"', '3 total'], false);
    }

    public function test_each_pager_keeps_the_others_cursor(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/eventRegistrations', 200, self::page([self::registration('RegRegRegRegRegRegReg1', 'Laser basics')], 'registrationsThree'));
        $this->api->respond('GET', self::PERSON.'/noShows', 200, self::page([self::noShow()], 'noShowsThree'));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $page = $this->get(self::PAGE.'?registrationsCursor=registrationsTwo&noShowsCursor=noShowsTwo')->assertOk();

        $this->assertSame(['cursor' => 'registrationsTwo', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PERSON.'/eventRegistrations')[0]['query'], 'A later page goes on in the list\'s own order, as the include gave the first.');
        $this->assertSame('noShowsTwo', $this->api->callsTo('GET', self::PERSON.'/noShows')[0]['query']['cursor']);
        $page->assertSee('href="http://localhost'.self::PAGE.'?noShowsCursor=noShowsTwo&amp;registrationsCursor=registrationsThree" rel="next" data-testid="nextPage" data-mh-target="'.ShowPerson::PAGED.'"', false);
        $page->assertSee('href="http://localhost'.self::PAGE.'?registrationsCursor=registrationsTwo&amp;noShowsCursor=noShowsThree" rel="next" data-testid="nextPage" data-mh-target="'.ShowPerson::PAGED.'"', false);
    }

    public function test_registrations_the_persons_read_could_not_give_say_so_in_their_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->respond('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PERSON.'/eventRegistrations', 503, self::refusal('unavailable', 'The registrations cannot be read now.'));
        $this->api->respond('GET', self::PERSON.'/noShows', 200, self::page([]));
        $this->api->respond('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['data-testid="registrations"', IncludeStatus::Failed->sentence(), 'data-testid="personNoShows"'], false);
    }

    public function test_the_page_of_a_person_the_caller_may_not_see_is_the_apis_refusal_and_reads_no_registration(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->always('GET', self::PERSON, 404, self::refusal('notFound', 'That was not found.'));

        $this->get(self::PAGE)->assertNotFound()->assertSee('That was not found.');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/eventRegistrations'));
    }

    /**
     * A registration of the person's as the API answers it: confirmed, made a week ago, for an event that
     * starts in a week, with no guests and no attendance yet.
     *
     * @param  string  $id  Its id.
     * @param  string  $title  Its event's title.
     * @param  array<string, mixed>  $fields  Fields to put in place of the defaults.
     * @return array<string, mixed>
     */
    private static function registration(string $id, string $title, array $fields = []): array
    {
        $person = ['id' => self::OTHER, 'etag' => '"r446e9351cdf2460d16339703b0a8097b"', 'name' => 'Sample Person'];

        return [
            'id' => $id,
            'etag' => '"reb040768a7d89d727da3fc72e58c0f1e"', 'event' => ['id' => self::EVENT, 'etag' => '"rbeedc563758bc719f91a3ee1c68d2007"', 'name' => $title], 'eventStartsAt' => self::at('+7 days'), 'person' => $person, 'registeredBy' => $person, 'registeredByIntegrationKey' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => self::at('-7 days'), 'confirmedAt' => self::at('-7 days'), 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null,
            'mayCancel' => true, 'mayCancelUntil' => self::at('+7 days'), 'mayChangePricingLevel' => false, 'mayMessage' => false, 'mayMessageUntil' => null, 'messageCount' => 0, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'linked' => [], 'noShow' => null, 'classReview' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null, 'notCompletedAt' => null,
            ...$fields,
        ];
    }

    /**
     * One no-show of the person's as listPersonNoShows answers it: a warning with no block.
     *
     * @return array<string, mixed>
     */
    private static function noShow(): array
    {
        return [
            'etag' => '"r61613610e43cd7f80badec4c5e3376b2"',
            'registration' => ['id' => 'RegRegRegRegRegRegReg9', 'etag' => '"re47f09635c75f3888a7aa9ea5fd5f09b"', 'event' => ['id' => self::EVENT, 'etag' => '"rbeedc563758bc719f91a3ee1c68d2007"', 'name' => 'Wood shop'], 'endsOn' => self::on('-10 days')],
            'noShow' => ['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null],
            'noShowExcuse' => null, 'block' => null,
        ];
    }
}
