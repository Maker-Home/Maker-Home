<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Sessions;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Sessions\PickSessionProgram;
use App\Support\Kit\NoPermission;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * New session in two steps (docs/design.md EVT-1, W-39, W-54, D317), with the client faked: the pick, one card
 * Program with New program… unfolding a new program's fields, whose Next goes on to the second step for the
 * program chosen or made; and the second step, drawn by the session's own view with no session, for every way
 * in (New session, Duplicate, Book an area, Schedule a session), under the record head with its title and the
 * program's name, its button, Back alone to where it was opened from, and neither More nor Discard; the three
 * sections a new session sends, and none it does not; every field and the button drawn disabled for a person
 * who may not make a session; and a refusal coming back to the page it was sent from, at its field, with what
 * was typed.
 */
final class NewSessionPageTest extends SessionsScreenTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    /** The idempotency key a new program is made with. */
    private const string PROGRAM_KEY = 'fedcba9876543210fedcba9876543210';

    /** What an admin who makes sessions holds. */
    private const array MAKER = [PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionPublisherEdit];

    public function test_the_pick_is_new_session_with_one_card_program_and_next(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">New session</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Next</button>', $head, 'Next, where Create stands on the second step.');
        $this->assertStringContainsString('href="http://localhost/admin/sessions" title="Back to Sessions" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head);
        $this->assertStringNotContainsString('data-testid="discard"', $head);
        $this->assertStringContainsString('A session belongs to a program. The program holds what every session of it shares: its name, description, picture, categories, who can come, how people register, prices and seats.', $html);
        $this->assertMatchesRegularExpression('#<form id="sessionPickForm"[^>]*action="http://localhost/admin/sessions/new"[^>]*data-mh-page#', $html, 'Next goes to another address, so it is sent as a page.');
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/programs"', $html);
        $this->assertStringContainsString('data-testid="programCard"', $html);
        foreach (['eventForm', 'sectionSession', 'name="startsAt"'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, $absent.' is the second step\'s.');
        }
    }

    public function test_next_with_a_program_chosen_goes_to_the_second_step_for_it_and_book_an_area_stays_book_an_area(): void
    {
        $this->holding(...self::MAKER);

        $this->post('/admin/sessions/new', ['programId' => self::PROGRAM])->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM.'&picked=1');
        $this->post('/admin/sessions/new', ['programId' => self::PROGRAM, 'hold' => '1'])->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM.'&picked=1&hold=1');

        $this->assertSame([], array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET')), 'Nothing is made.');
    }

    public function test_next_with_no_program_chosen_is_refused_at_its_field(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $this->post('/admin/sessions/new', ['programId' => ''])->assertRedirect('http://localhost/admin/sessions/new');

        $this->get('/admin/sessions/new')->assertOk()->assertSee(e(PickSessionProgram::NO_PROGRAM), false);
    }

    public function test_new_program_unfolds_the_fields_of_a_new_event_program_registration_among_them_shown_only_while_it_is_chosen(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate, PermissionKey::MembersItemCreate, PermissionKey::MembersItemEdit]);
        $this->scriptChoices();

        $plain = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        $chosen = (string) $this->get('/admin/sessions/new?program=new')->assertOk()->getContent();

        $folded = self::newProgramFields($plain);
        $this->assertSame('programId:new', $folded->getAttribute('data-mh-shown-when'), 'Shown while New program… is chosen, as the combobox picks it.');
        $this->assertTrue($folded->hasAttribute('hidden'), 'Folded while no program is chosen.');
        $this->assertFalse(self::newProgramFields($chosen)->hasAttribute('hidden'), 'Unfolded where New program… is chosen.');
        $this->assertMatchesRegularExpression('#<input type="hidden" name="programId" value="new"#', $chosen, 'The combobox holds New program….');
        $fields = (string) self::newProgramFields($chosen)->innerHTML;
        $this->assertMatchesRegularExpression('#data-testid="newProgramType">.*?<p class="mb-0">Event</p>#s', $fields, 'Its type is Event, as words.');
        foreach (['name="name"', 'name="description"', 'name="picture"', 'data-testid="newProgramCategories"', 'name="whoCanCome[audience]"', 'name="agreementsAsked"', 'name="seats"', 'name="pricingLevels[__place__][memberPrice]"',
            'Switch pricing level', 'name="keepsMaterialsFee"', 'data-testid="listedItems"', 'name="programIdempotencyKey"', 'name="registration" value="here" checked', 'name="registration" value="none"', 'It is free.'] as $field) {
            $this->assertStringContainsString($field, $fields, $field.' is among the new program\'s fields.');
        }
    }

    public function test_next_with_new_program_creates_it_of_type_event_and_goes_to_the_second_step_for_it(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);

        $this->post('/admin/sessions/new', [...self::withNewProgram(), 'registration' => 'none'])->assertRedirect('http://localhost/admin/sessions/new?program='.self::EVENT_PROGRAM.'&picked=1');

        $writes = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame(['POST /api/v1/programs'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $writes), 'The program alone: the session is made on the second step.');
        $this->assertSame(['name' => 'Open night', 'type' => 'event', 'description' => 'Bring a project.', 'pricingLevels' => [['memberPrice' => ['amount' => 0, 'currency' => 'USD'], 'nonmemberPrice' => ['amount' => 500, 'currency' => 'USD']]],
            'seats' => 30, 'categoryIds' => [self::CATEGORY], 'agreementsAsked' => true, 'registration' => 'none', 'whoCanCome' => ['audience' => 'everyone', 'ageLines' => []]], $writes[0]['body'], 'The program\'s fields, of type Event, how people register among them.');
        $this->assertSame(self::PROGRAM_KEY, $writes[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_new_program_draws_a_line_for_each_of_the_organizations_age_bands_and_next_sends_them(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->scriptChoices();
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);

        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();
        $this->post('/admin/sessions/new', ['programId' => 'new', 'name' => 'Open night',
            'whoCanCome' => ['audience' => 'members', 'ageLines' => [['fromAge' => '0', 'line' => 'notAtAll'], ['fromAge' => '16', 'line' => 'withGuardian'], ['fromAge' => '18', 'line' => 'alone']]],
        ])->assertRedirect('http://localhost/admin/sessions/new?program='.self::EVENT_PROGRAM.'&picked=1');

        foreach ([0 => '0', 1 => '16', 2 => '18'] as $place => $fromAge) {
            $this->assertStringContainsString('<input type="hidden" name="whoCanCome[ageLines]['.$place.'][fromAge]" value="'.$fromAge.'">', $html);
            $this->assertStringContainsString('name="whoCanCome[ageLines]['.$place.'][line]" value="alone" checked', $html, 'Each band starts on its own.');
        }
        $this->assertSame(['audience' => 'members', 'ageLines' => [['fromAge' => 0, 'line' => 'notAtAll'], ['fromAge' => 16, 'line' => 'withGuardian'], ['fromAge' => 18, 'line' => 'alone']]],
            ((array) $this->api->callsTo('POST', '/api/v1/programs')[0]['body'])['whoCanCome'] ?? null);
    }

    public function test_a_new_program_following_the_organizations_settings_sends_its_terms_and_the_materials_fee_as_null(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);

        $this->post('/admin/sessions/new', [...self::withNewProgram(), 'followsOrganizationSettings' => '1'])->assertRedirect('http://localhost/admin/sessions/new?program='.self::EVENT_PROGRAM.'&picked=1');

        $program = (array) $this->api->callsTo('POST', '/api/v1/programs')[0]['body'];
        $sent = array_intersect_key($program, array_flip(['registrationClosesHoursBefore', 'cancelHoursBefore', 'cancellationFeePercent', 'keepsMaterialsFee']));
        ksort($sent);
        $this->assertSame(['cancelHoursBefore' => null, 'cancellationFeePercent' => null, 'keepsMaterialsFee' => null, 'registrationClosesHoursBefore' => null], $sent, 'Each follows the setting, the materials fee with them.');
    }

    public function test_a_refused_new_program_comes_back_to_the_pick_with_what_was_typed_and_nothing_made(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate]);
        $this->scriptChoices();
        $words = 'Give the program a name of 120 characters at most.';
        $this->api->respond('POST', '/api/v1/programs', 400, self::refused('invalidArgument', $words, ['name' => $words]));

        $this->post('/admin/sessions/new', self::withNewProgram())->assertRedirect('http://localhost/admin/sessions/new');
        $html = (string) $this->get('/admin/sessions/new')->assertOk()->getContent();

        $this->assertStringContainsString($words, $html);
        $this->assertStringContainsString('value="Open night"', $html, 'The name typed is kept.');
        $this->assertFalse(self::newProgramFields($html)->hasAttribute('hidden'), 'New program… stays chosen, its fields unfolded.');
    }

    public function test_a_picture_refused_leaves_the_program_made_and_the_second_step_says_so(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramCreate, PermissionKey::EventsProgramEdit]);
        $this->scriptChoices();
        $words = 'Send a picture no larger than 5 MB.';
        $this->api->respond('POST', '/api/v1/programs', 201, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('PUT', '/api/v1/programs/'.self::EVENT_PROGRAM.'/picture', 400, self::refused('invalidArgument', $words, []));
        $this->api->fallback('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);

        $this->post('/admin/sessions/new', [...self::withNewProgram(), 'picture' => UploadedFile::fake()->createWithContent('picture.png', "\x89PNG\r\n\x1a\npicture")])
            ->assertRedirect('http://localhost/admin/sessions/new?program='.self::EVENT_PROGRAM.'&picked=1');
        $html = (string) $this->get('/admin/sessions/new?program='.self::EVENT_PROGRAM.'&picked=1')->assertOk()->getContent();

        $writes = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame(['POST /api/v1/programs', 'PUT /api/v1/programs/'.self::EVENT_PROGRAM.'/picture'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $writes));
        $this->assertStringContainsString(e("The program's picture was not saved: ".$words), $html, 'The second step says the picture was not saved.');
    }

    public function test_the_second_step_is_new_session_of_its_program_with_back_to_where_it_was_opened_from(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $picked = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM.'&picked=1')->assertOk()->getContent();
        $this->scriptChoices();
        $scheduled = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->getContent();

        $head = InPlace::part($picked, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">New session</h1>', $head);
        $this->assertStringContainsString('data-testid="newSessionOf">of <a href="http://localhost/admin/programs/'.self::PROGRAM.'" data-testid="newSessionProgram">Sample program</a>', $head, 'After the title, of the program.');
        $this->assertStringContainsString('data-testid="save">Create</button>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/sessions/new" title="Back to New session" data-testid="back"', $head, 'Opened from the pick, Back leads to it.');
        $this->assertStringContainsString('href="http://localhost/admin/programs/'.self::PROGRAM.'" title="Back to Sample program" data-testid="back"', InPlace::part($scheduled, 'eventHead'), 'Opened from the program, Back leads to it.');
        $this->assertStringNotContainsString('data-testid="more"', $head);
        $this->assertStringContainsString("What people read about it, who can come, how people register, prices and seats are the program's, the same for every session of it. Here you set when and where this session runs, who teaches it, and anything it has to say of its own.", $picked);
        $this->assertStringContainsString('It is created as a draft, which nobody else sees until it is published.', $picked);
        $this->assertStringContainsString('<input type="hidden" name="programId" value="'.self::PROGRAM.'">', $picked, 'The program is known as the page is drawn.');
        $this->assertStringNotContainsString('data-testid="programChoice"', $picked, 'No combobox.');
        $this->assertMatchesRegularExpression('#<form id="eventForm"[^>]*action="http://localhost/admin/sessions"[^>]*data-mh-page#', $picked);
        foreach (['eventSessionSection', 'eventProgramSection'] as $section) {
            $this->assertStringContainsString('id="'.$section.'"', $picked, $section);
        }
        $this->assertStringNotContainsString('id="eventLinksSection"', $picked, 'Two tabs: the links and where it is posted stand on Session.');
        $this->assertStringContainsString('data-testid="programFactDocuments">Documents: None · Links: None. They are set on the program.</dd>', $picked, 'The program\'s documents and links, counted in its card.');
        foreach (['sectionRegistrations', 'sectionPay', 'eventRanges', 'eventNotices', 'waitlist'] as $absent) {
            $this->assertStringNotContainsString('"'.$absent.'"', $picked, "{$absent} is not drawn: it is of a session that exists.");
        }
        $this->assertMatchesRegularExpression('#id="eventSessionSection".*data-testid="whenAndWhere".*name="startsAt".*data-testid="instructors".*data-testid="description".*data-testid="note".*data-testid="eventLinksGroup".*data-testid="private".*data-testid="programFacts".*data-testid="postingCard".*id="eventProgramSection"#s', $picked, 'When and where, Who teaches it, What this session says of its own with its links between the note and Private, and The program beside them with Where it is posted under it.');
        $this->assertStringContainsString('name="repeat"', $picked, 'Its date and time with Repeat under them.');
        $this->assertStringContainsString("Every session of the program starts with these. A session rarely needs its own. Switch one off to set this session's own; after Create, a change to the program does not reach this session.", $picked);
        $this->assertStringContainsString('data-testid="termsFollowProgram"', $picked, 'Use the program\'s terms.');
        $this->assertMatchesRegularExpression('#name="accessFollowsProgram" value="1"[^>]*checked#', $picked, 'Use the program\'s access, on from the start.');
    }

    public function test_duplicate_names_the_event_it_starts_from_and_back_leads_to_that_event(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();
        $from = self::managed(['state' => 'published'], ['type' => 'event', 'program' => ['id' => self::EVENT_PROGRAM, 'etag' => '"r0e1f2a3b4c5d6e7f8a9b0c1d2e3f4a5b"', 'name' => 'Open night'], 'title' => 'Open night']);
        $this->api->respond('GET', '/api/v1/sessions/'.self::EVENT, 200, $from);
        $this->api->fallback('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);

        $html = (string) $this->get('/admin/sessions/new?from='.self::EVENT)->assertOk()->getContent();
        $day = (new \DateTimeImmutable($from['startsAt']))->setTimezone(new \DateTimeZone(self::ZONE))->format('D j M');

        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">Duplicate the session</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Create</button>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/sessions/'.self::EVENT.'" title="Back to Open night" data-testid="back"', $head);
        $this->assertStringContainsString('Starting from Open night, '.$day.': what you leave empty is taken from it, all but its date and time.', $html);
        $this->assertStringContainsString('name="fromSessionId" value="'.self::EVENT.'"', $html);
    }

    public function test_book_an_area_says_book_the_area_and_posts_nowhere(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();

        $pick = (string) $this->get('/admin/sessions/new?hold=1')->assertOk()->getContent();
        $this->scriptChoices();
        $html = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM.'&picked=1&hold=1')->assertOk()->getContent();

        $this->assertStringContainsString('name="hold" value="1"', $pick, 'The pick carries Book an area on.');
        $head = InPlace::part($html, 'eventHead');
        $this->assertStringContainsString('<h1 class="page-title">Book an area</h1>', $head);
        $this->assertStringContainsString('data-testid="save">Book the area</button>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/sessions/new?hold=1" title="Back to New session" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="postingCard"', $html, 'A private use of an area is posted nowhere.');
        $this->assertStringContainsString('name="hold" value="1"', $html);
        $this->assertMatchesRegularExpression('#name="private" value="1" checked[^>]*>#', $html);
    }

    public function test_create_sends_the_session_alone_with_its_access_then_sets_its_links_and_instructors(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsSessionLinkEdit, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView]);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/links', 200, self::managed());
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/instructors', 200, self::managed());

        $html = (string) $this->get('/admin/sessions/new?program='.self::EVENT_PROGRAM.'&picked=1')->assertOk()->getContent();
        foreach (['eventAccessGroup', 'eventLinksGroup', 'eventInstructorPicks'] as $group) {
            $this->assertStringContainsString('data-testid="'.$group.'"', $html, $group.' is asked on the new session\'s page.');
        }
        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/people"', $html, 'An event\'s hosts are searched from the roll.');
        $this->assertSame(1, preg_match('#name="access\[drawn\]" value="([^"]*)"#', $html, $access));
        $this->assertSame(1, preg_match('#name="linksDrawn" value="([^"]*)"#', $html, $links));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM, 'picked' => '1', 'note' => 'Doors at six.', 'private' => '0',
            'accessFollowsProgram' => '0',
            'access' => ['sent' => '1', 'drawn' => html_entity_decode($access[1] ?? ''), 'areaIds' => [A::id('shop')], 'startsBeforeMinutes' => '15', 'endsAfterMinutes' => '15', 'instructorFirstAtOutsideDoors' => '1'],
            'linksDrawn' => html_entity_decode($links[1] ?? ''), 'links' => [['title' => 'Slides', 'url' => 'https://example.org/slides', 'position' => '']],
            'instructorIds' => [A::id('sam')],
        ])->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);

        $writes = array_values(array_filter($this->api->callsBesideTheOrganization(), static fn (array $call): bool => $call['method'] !== 'GET'));
        $this->assertSame(['POST /api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 'PUT /api/v1/sessions/'.self::EVENT.'/links', 'PUT /api/v1/sessions/'.self::EVENT.'/instructors'], array_map(static fn (array $call): string => $call['method'].' '.$call['path'], $writes), 'createSession alone makes it; no program is made here.');
        $made = (array) $writes[0]['body'];
        $this->assertSame(['startsAt' => self::newStart(), 'private' => false, 'note' => 'Doors at six.'], array_diff_key($made, ['access' => true]), 'The session\'s own fields alone, and no registration: it is the program\'s.');
        $this->assertSame(['areaIds' => [A::id('shop')], 'tools' => [], 'startsBeforeSeconds' => 900, 'endsAfterSeconds' => 900, 'instructorFirstAtOutsideDoors' => true, 'unlockAreas' => []], $made['access'] ?? null, 'Access switched off its program\'s and changed is sent with the session.');
        $this->assertSame([['links' => [['title' => 'Slides', 'url' => 'https://example.org/slides', 'description' => '']]]], array_column($this->api->callsTo('PUT', '/api/v1/sessions/'.self::EVENT.'/links'), 'body'));
        $this->assertSame([['personIds' => [A::id('sam')]]], array_column($this->api->callsTo('PUT', '/api/v1/sessions/'.self::EVENT.'/instructors'), 'body'));
    }

    public function test_a_refused_link_after_the_event_is_made_leads_to_its_page_with_the_refusal_and_the_links_typed(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionLinkEdit);
        $this->scriptChoices();
        $words = 'Give a link a web address that starts with https.';
        $this->api->fallback('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed(['links' => []]));
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/links', 400, self::refused('invalidArgument', $words, ['links.0.url' => $words]));
        $html = (string) $this->get('/admin/sessions/new?program='.self::EVENT_PROGRAM)->assertOk()->getContent();
        $this->assertSame(1, preg_match('#name="linksDrawn" value="([^"]*)"#', $html, $links));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM,
            'linksDrawn' => html_entity_decode($links[1] ?? ''), 'links' => [['title' => 'Slides', 'url' => 'ftp://example.org/slides', 'position' => '']]])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions'), 'The session is made once.');
        $page->assertSee($words)->assertSee('value="ftp://example.org/slides"', false);
    }

    public function test_a_refused_instructor_after_the_event_is_made_is_named_on_its_page_as_not_added(): void
    {
        $this->holding(PermissionKey::EventsSessionCancel, PermissionKey::EventsSessionCreate, PermissionKey::EventsSessionEdit, PermissionKey::EventsSessionPublish, PermissionKey::EventsSessionAreaView, PermissionKey::EventsSessionChangeRequestListView, PermissionKey::EventsSessionPublisherEdit, PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView, PermissionKey::EventsSessionLinkEdit);
        $this->scriptChoices();
        $words = 'Only the program\'s instructors teach its classes.';
        $this->api->respond('POST', '/api/v1/programs/'.self::EVENT_PROGRAM.'/sessions', 201, self::managed());
        $this->api->fallback('GET', '/api/v1/sessions/'.self::EVENT, 200, self::managed());
        $this->api->respond('PUT', '/api/v1/sessions/'.self::EVENT.'/instructors', 422, self::refused('notProgramInstructor', $words, []));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::EVENT_PROGRAM, 'instructorIds' => [A::id('sam')], 'mhPillNames' => ['instructorIds' => [A::id('sam') => 'Sam Example']]])
            ->assertRedirect('http://localhost/admin/sessions/'.self::EVENT);
        $page = $this->get('/admin/sessions/'.self::EVENT)->assertOk();

        $page->assertSee($words)->assertSee('Not added: Sam Example.');
    }

    public function test_a_new_class_offers_its_program_s_instructors_alone(): void
    {
        $this->holding(...[...self::MAKER, PermissionKey::EventsProgramInstructorView]);
        $this->scriptChoices();

        $html = (string) $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk()->getContent();

        $this->assertStringContainsString('data-mh-combobox-source="http://localhost/admin/picks/program-instructors?within='.self::PROGRAM.'"', $html, 'A class\'s instructors are searched among its program\'s.');
        $this->assertStringContainsString('value="add instructorIds instructors '.self::PROGRAM.'"', $html, 'With script off, Add opens the same search.');
    }

    public function test_a_refusal_comes_back_to_the_page_it_was_sent_from_at_its_field_with_what_was_typed(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();
        $words = 'Give it a note of 2000 characters at most.';
        $this->api->respond('POST', '/api/v1/programs/'.self::PROGRAM.'/sessions', 400, self::refused('invalidArgument', $words, ['note' => $words]));

        $this->post('/admin/sessions', [...self::startTyped(), 'idempotencyKey' => self::KEY, 'programId' => self::PROGRAM, 'fixedProgram' => self::PROGRAM, 'note' => 'Bring gloves.'])
            ->assertRedirect('http://localhost/admin/sessions/new?program='.self::PROGRAM);
        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();

        self::assertNoteKept($page, $words);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part((string) $page->getContent(), 'eventHead'), 'The head starts with its changes not saved.');
    }

    public function test_the_instructors_are_drawn_with_their_add_disabled_for_a_person_who_may_not_search_the_roll(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();
        $this->api->fallback('GET', '/api/v1/programs/'.self::EVENT_PROGRAM, 200, ['etag' => '"rd6019b7a6d7db184c694b9920025c996"', ...self::program(self::EVENT_PROGRAM, 'Open night'), 'type' => 'event']);

        $html = (string) $this->get('/admin/sessions/new?program='.self::EVENT_PROGRAM)->assertOk()->getContent();

        $line = substr($html, (int) strpos($html, 'data-testid="eventInstructorPicks"'));
        $line = substr($line, 0, (int) strpos($line, '</fieldset>'));
        $this->assertStringContainsString(NoPermission::WORDS, $line);
        $this->assertMatchesRegularExpression('#<button[^>]*data-mh-pills-add[^>]*disabled#', $line, 'Add an instructor is drawn disabled.');
    }

    public function test_every_field_and_next_and_create_are_drawn_disabled_for_a_person_who_may_not_make_an_event(): void
    {
        $this->holding(PermissionKey::EventsSessionView, PermissionKey::EventsSessionPublisherView);
        $this->scriptChoices();

        $pick = $this->get('/admin/sessions/new')->assertOk();
        $this->scriptChoices();
        $page = $this->get('/admin/sessions/new?program='.self::PROGRAM)->assertOk();

        self::assertControlDisabled($pick, 'save');
        $this->assertMatchesRegularExpression('#<fieldset disabled[^>]*data-testid="pickFields"#', (string) $pick->getContent());
        self::assertControlDisabled($page, 'save');
        $html = (string) $page->getContent();
        $this->assertMatchesRegularExpression('#<fieldset disabled[^>]*data-testid="eventOwnFields"#', $html);
        $this->assertMatchesRegularExpression('#<fieldset disabled[^>]*data-testid="eventTimes"#', $html);
        $this->assertMatchesRegularExpression('#<fieldset disabled[^>]*data-testid="eventPriceFields"#', $html);
    }

    public function test_the_combobox_rows_end_with_new_program_which_with_script_off_opens_the_pick_with_it_chosen(): void
    {
        $this->holding(...self::MAKER);
        $this->scriptChoices();
        $next = self::at('+4 days');
        $this->api->respond('GET', '/api/v1/programs', 200, A::list([
            ['etag' => '"r3cea489a4b7dd35882f13a3ea8256ca9"', ...self::program(self::PROGRAM, 'Sample safety class'), 'nextSession' => ['id' => self::EVENT, 'etag' => '"r8a1b52a83fedf694f8ff3e0f632184b5"', 'title' => 'Sample safety class', 'startsAt' => $next], 'instructorCount' => 3],
            ['etag' => '"r9a8354db0ca2b85cdbab37689b2c364f"', ...self::program(self::EVENT_PROGRAM, 'Wood Wednesday'), 'type' => 'event'],
        ]));

        $rows = (string) $this->get('/admin/picks/programs?search=wood')->assertOk()->getContent();

        $this->assertSame('wood', $this->api->callsTo('GET', '/api/v1/programs')[0]['query']['search'] ?? null, 'The programs are searched by the server.');
        preg_match_all('#data-mh-combobox-option data-id="([^"]+)"#', $rows, $ids);
        $this->assertSame([self::PROGRAM, self::EVENT_PROGRAM, 'new'], $ids[1], 'New program… is always the last row.');
        $day = (new \DateTimeImmutable($next))->setTimezone(new \DateTimeZone(self::ZONE))->format('D j M');
        $this->assertMatchesRegularExpression('#data-id="'.self::PROGRAM.'" data-name="Sample safety class"\s+data-detail="Next '.$day.' · 3 instructors"\s+data-type="Class"#', $rows, 'Each row says its type and its next session.');
        $this->assertStringContainsString('href="http://localhost/admin/sessions/new?program=new"', $rows, 'With script off, New program… opens the pick with it chosen.');
    }

    /**
     * The pick as sent with New program… chosen and its fields typed.
     *
     * @return array<string, mixed>
     */
    private static function withNewProgram(): array
    {
        return [PickSessionProgram::PROGRAM_KEY => self::PROGRAM_KEY, 'programId' => 'new',
            'name' => 'Open night', 'description' => 'Bring a project.', 'categoryIds' => [self::CATEGORY], 'whoCanCome' => ['audience' => 'everyone'], 'agreementsAsked' => '1',
            'pricingLevels' => [['memberPrice' => '0', 'nonmemberPrice' => '5']], 'seats' => '30'];
    }

    /**
     * The fields of a new program as New session draws them.
     *
     * @param  string  $html  The page.
     */
    private static function newProgramFields(string $html): Element
    {
        $fields = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-testid="newProgramFields"]');
        self::assertNotNull($fields, 'The page draws the new program\'s fields.');

        return $fields;
    }

    /**
     * The note drawn as typed, with the refusal at its field.
     *
     * @param  TestResponse<Response>  $page  The page.
     * @param  string  $words  The refusal's words.
     */
    private static function assertNoteKept(TestResponse $page, string $words): void
    {
        $page->assertSee('Bring gloves.</textarea>', false)->assertSee($words);
    }
}
