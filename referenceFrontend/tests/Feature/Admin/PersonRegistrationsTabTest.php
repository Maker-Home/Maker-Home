<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPersonRegistrations;
use App\Support\Kit\NoPermission;
use Tests\Support\PricingLevelAnswers;

/**
 * The Registrations tab of a person's page as an admin reads it (docs/design.md ADM-2, EVT-7, EVT-8,
 * EVT-21, R582): the person's registrations, the newest first, ten at a time, and under them the No-shows
 * card, moved here from the Overview. Each card is read only where the caller may see it, and the tab is
 * drawn disabled for an admin who may see neither. The No-shows card's acts come back here
 * (NoShowsScreensTest).
 */
final class PersonRegistrationsTabTest extends AdminTestCase
{
    private const string PERSON = '/api/v1/people/'.self::OTHER;

    private const string PAGE = '/admin/people/'.self::OTHER;

    private const string TAB = '/admin/people/'.self::OTHER.'/registrations';

    private const string EVENT = 'EventEventEventEvent01';

    public function test_the_strip_draws_the_tab_between_access_and_messages(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk()->assertSeeInOrder(['>Access<', 'href="http://localhost'.self::TAB.'"', '>Registrations</a>', '>Messages<'], false);
    }

    public function test_the_permission_to_read_blocks_alone_opens_the_tab(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $this->get(self::PAGE)->assertOk()->assertSee('href="http://localhost'.self::TAB.'"', false);
    }

    public function test_the_strip_draws_the_tab_disabled_for_an_admin_with_neither_permission(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();

        $this->assertStringContainsString('<a class="opacity-50" aria-disabled="true" title="'.NoPermission::WORDS.'">Registrations<span class="visually-hidden">, '.NoPermission::WORDS.'</span></a>', $html);
        $this->assertStringNotContainsString('href="http://localhost'.self::TAB.'"', $html);
    }

    public function test_the_tab_reads_the_registrations_newest_first_and_draws_both_cards(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/eventRegistrations', 200, self::page([
            self::registration('RegRegRegRegRegRegReg1', 'Laser basics', ['completedAt' => self::at('-1 hour'), 'attendance' => 'attended', 'guestCount' => 2]),
            self::registration('RegRegRegRegRegRegReg2', 'Welding basics', ['attendance' => 'attended']),
            self::registration('RegRegRegRegRegRegReg3', 'Wood shop', ['attendance' => 'noShow']),
            self::registration('RegRegRegRegRegRegReg4', 'Open house', ['state' => 'awaitingPayment', 'confirmedAt' => null, 'eventStartsAt' => null]),
            self::registration('RegRegRegRegRegRegReg5', 'Soldering', ['state' => 'canceled', 'canceledAt' => self::at('-3 days')]),
        ]));
        $this->api->answer('GET', self::PERSON.'/noShows', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $page = $this->get(self::TAB)->assertOk();
        $html = (string) $page->getContent();

        $this->assertSame(['sort' => '-createdAt', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PERSON.'/eventRegistrations')[0]['query']);
        $page->assertSeeInOrder(['id="tabPanel"', 'data-testid="registrations"', 'Event', 'Starts', 'Registered', 'Status', 'Attendance',
            'Laser basics', '+2 guests', 'Confirmed', 'Completed',
            'Welding basics', 'Confirmed', 'Attended',
            'Wood shop', 'Confirmed', 'No-show',
            'Open house', 'No date yet', 'Awaiting payment',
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
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/eventRegistrations', 200, self::page([]));

        $this->get(self::TAB)->assertOk()->assertSee('No registrations.');
    }

    public function test_the_no_shows_card_is_left_out_without_the_permission_to_read_blocks(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/eventRegistrations', 200, self::page([]));

        $this->get(self::TAB)->assertOk()->assertSee('data-testid="registrations"', false)->assertDontSee('data-testid="personNoShows"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/registrationBlocks'));
    }

    public function test_the_registrations_card_is_left_out_without_the_permission_to_read_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/noShows', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $this->get(self::TAB)->assertOk()->assertSee('data-testid="personNoShows"', false)->assertDontSee('data-testid="registrations"', false);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/eventRegistrations'));
    }

    public function test_the_tab_opened_by_its_address_without_either_permission_says_so_in_its_panel(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));

        $page = $this->get(self::TAB)->assertOk();

        $page->assertSeeInOrder(['id="tabStrip"', '>Registrations<', 'id="tabPanel"', 'data-testid="noPermission"', NoPermission::WORDS], false);
        $this->assertSame(['/api/v1/tokens/current', self::PERSON, '/api/v1/organization'], array_column($this->api->calls, 'path'), 'Nothing of the tab is read.');
    }

    public function test_each_pager_keeps_the_others_cursor(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/eventRegistrations', 200, self::page([self::registration('RegRegRegRegRegRegReg1', 'Laser basics')], 'registrationsThree'));
        $this->api->answer('GET', self::PERSON.'/noShows', 200, self::page([self::noShow()], 'noShowsThree'));
        $this->api->answer('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $page = $this->get(self::TAB.'?registrationsCursor=registrationsTwo&noShowsCursor=noShowsTwo')->assertOk();

        $this->assertSame(['sort' => '-createdAt', 'cursor' => 'registrationsTwo', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PERSON.'/eventRegistrations')[0]['query']);
        $this->assertSame('noShowsTwo', $this->api->callsTo('GET', self::PERSON.'/noShows')[0]['query']['cursor']);
        $page->assertSee('href="http://localhost'.self::TAB.'?noShowsCursor=noShowsTwo&amp;registrationsCursor=registrationsThree" rel="next" data-testid="nextPage" data-mh-target="'.ShowPersonRegistrations::PAGED.'"', false);
        $page->assertSee('href="http://localhost'.self::TAB.'?registrationsCursor=registrationsTwo&amp;noShowsCursor=noShowsThree" rel="next" data-testid="nextPage" data-mh-target="'.ShowPersonRegistrations::PAGED.'"', false);
    }

    public function test_a_refused_read_is_drawn_in_its_card_in_the_apis_words(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPrivatePhotoView, PermissionKey::EventsEventRegistrationView, PermissionKey::EventsEventRegistrationMineView, PermissionKey::EventsRegistrationBlockView, PermissionKey::EventsNoShowAppealView);
        $this->api->answer('GET', self::PERSON, 200, self::person(self::OTHER));
        $this->api->answer('GET', self::PERSON.'/eventRegistrations', 503, self::refusal('unavailable', 'The registrations cannot be read now.'));
        $this->api->answer('GET', self::PERSON.'/noShows', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/registrationBlocks', 200, self::page([]));

        $this->get(self::TAB)->assertOk()->assertSeeInOrder(['data-testid="registrations"', 'The registrations cannot be read now.', 'data-testid="personNoShows"'], false);
    }

    public function test_the_tab_of_a_person_the_caller_may_not_see_is_the_apis_refusal(): void
    {
        $this->holding(...PermissionKey::cases());
        $this->api->always('GET', self::PERSON, 404, self::refusal('notFound', 'That was not found.'));

        $this->get(self::TAB)->assertNotFound()->assertSee('That was not found.');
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
            'etag' => '"reb040768a7d89d727da3fc72e58c0f1e"', 'eventId' => self::EVENT, 'eventTitle' => $title, 'eventStartsAt' => self::at('+7 days'), 'person' => $person, 'registeredBy' => $person, 'registeredByIntegrationKeyId' => null,
            'state' => 'confirmed', 'priceFor' => 'member', 'price' => ['amount' => 0, 'currency' => 'USD'], 'invoiceId' => null, 'withoutCharge' => false,
            'reason' => null, 'createdAt' => self::at('-7 days'), 'confirmedAt' => self::at('-7 days'), 'canceledAt' => null, 'pricingLevel' => PricingLevelAnswers::summary(), 'cancelReason' => null, 'fullRefundUntil' => null,
            'mayCancel' => true, 'mayCancelUntil' => self::at('+7 days'), 'mayChangePricingLevel' => false, 'pricingLevelChangeUntil' => null, 'materialsFeeKeptFrom' => null, 'guestCount' => 0, 'restsOn' => [], 'heldUp' => [], 'noShow' => null, 'passIssuedAt' => null, 'checkedInAt' => null, 'attendance' => null, 'completedAt' => null,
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
            'registration' => ['id' => 'RegRegRegRegRegRegReg9', 'etag' => '"re47f09635c75f3888a7aa9ea5fd5f09b"', 'eventId' => self::EVENT, 'eventTitle' => 'Wood shop', 'endsOn' => self::on('-10 days')],
            'noShow' => ['counts' => true, 'step' => 1, 'acknowledgedAt' => null, 'excusedAt' => null],
            'noShowExcuse' => null, 'block' => null,
        ];
    }
}
