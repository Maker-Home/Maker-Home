<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\People\ShowPerson;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Kit\NoPermission;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The list of people, a new person, a person's page with the forms its Details and Guardians cards open, and merging
 * two records: what each sends the API and shows of its answers, and every refusal in the API's words (ADM-1, ADM-2,
 * MEM-1, MEM-13, MEM-14, AGE-8, MIG-25).
 */
final class PeopleTest extends AdminTestCase
{
    private const string PEOPLE = '/api/v1/people';

    /** The person's version tag after their legal name is set. */
    private const string NAMED = '"r1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a"';

    /** The person's version tag after their date of birth is changed. */
    public function test_the_list_sends_its_search_filters_and_sort_and_pages_with_the_cursor(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersPlanView, PermissionKey::MembersPersonCreate);
        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER, ['displayName' => 'Ada Sample', 'suspended' => true])], 'peopleNext'));
        $this->api->respond('GET', '/api/v1/plans', 200, self::page([self::plan('Planan01')]));

        $response = $this->get('/admin/people?search=ada&status=grace&planId=Planan01&suspended=yes&hasSignIn=no&sort=-displayName')->assertOk();

        $this->assertSame(['search' => 'ada', 'status' => 'grace', 'planId' => 'Planan01', 'suspended' => 'true', 'hasSignIn' => 'false', 'sort' => '-displayName', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $response->assertSee('Ada Sample')->assertSee('Suspended')->assertSee('Sample plan')->assertSee('New person');
        $response->assertSee('cursor=peopleNext', false)->assertSee('search=ada', false);
        self::assertNothingInline($response);
    }

    public function test_the_list_is_a_table_that_stacks_with_a_column_only_where_the_api_answers_its_field(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->respond('GET', self::PEOPLE, 200, self::page([
            self::person(self::OTHER, ['displayName' => 'Ada Sample', 'legalName' => 'Adaeze Sample-Legal', 'status' => 'grace']),
            self::person(self::THIRD, ['displayName' => 'Bo Sample', 'status' => null, 'phone' => null]),
        ]));
        $this->api->respond('GET', self::PEOPLE, 200, self::page([['id' => self::OTHER, 'etag' => '"r7f2646f5cebe566c4648782b549daea1"', 'displayName' => 'Name Only']]));

        $full = (string) $this->get('/admin/people')->assertOk()->getContent();
        $bare = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<table class="table table-vcenter mh-table card-table mh-table--wide" data-testid="people"\s+aria-label="People"\s*>#', $full);
        $this->assertStringContainsString('<th scope="col">Display name</th>', $full);
        $this->assertStringContainsString('<th scope="col">Legal name</th>', $full);
        $this->assertStringContainsString('<td data-label="Legal name">Adaeze Sample-Legal</td>', $full, 'The legal name stands in its own column beside the display name.');
        $this->assertStringContainsString('>Ada Sample</a>', $full, 'The row leads with the display name.');
        $this->assertStringContainsString('<th scope="col">Status</th>', $full);
        $this->assertMatchesRegularExpression('#<td data-label="Status"><span class="badge bg-warning-lt" data-testid="standingBadge">Payment late \(grace period\)</span>\s*</td>#', $full);
        $this->assertStringContainsString('<td data-break="" data-label="Email">sample@example.org</td>', $full, 'An email address may break inside it, so the table shrinks to fit its card between a phone and a wide desktop.');
        $this->assertStringContainsString('<td data-minor="" data-label="Phone">+15555550100</td>', $full, 'The phone is left out of a row as a phone draws it.');
        $this->assertStringContainsString('data-label="Created"', $full);
        $this->assertStringContainsString('Name Only', $bare);
        foreach (['>Legal name</th>', '<th scope="col">Status</th>', '>Email</th>', '>Phone</th>', '>Created</th>'] as $absent) {
            $this->assertStringNotContainsString($absent, $bare, 'No column is drawn for a field the API answered for nobody on the page.');
        }
        $this->assertStringNotContainsString('table-responsive', $full, 'The table stacks on a phone and does not scroll sideways.');
        $this->assertMatchesRegularExpression('#<div class="mh-table-box" tabindex="0" role="region" aria-label="People, which scrolls sideways where it is wider than the page">\s*<table class="table table-vcenter mh-table card-table mh-table--wide"#', $full, 'Wider than its card, the table scrolls inside it, and the page does not.');
    }

    public function test_a_member_shows_their_plan_and_paid_through_day_and_a_person_with_no_membership_shows_neither(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $paidThrough = (new \DateTimeImmutable('today'))->modify('+20 days');
        $this->api->respond('GET', self::PEOPLE, 200, self::page([
            self::person(self::OTHER, ['displayName' => 'Ada Sample', 'status' => 'good', 'plan' => ['id' => 'Planan01', 'etag' => '"r0fa8ebb926eb7fc0dfcf8403b0b06031"', 'name' => 'Sample plan'], 'paidThrough' => $paidThrough->format('Y-m-d')]),
            self::person(self::THIRD, ['displayName' => 'Bo Sample', 'status' => null, 'plan' => null, 'paidThrough' => null]),
        ]));
        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person(self::THIRD, ['displayName' => 'Bo Sample', 'status' => null, 'plan' => null, 'paidThrough' => null])]));

        $full = (string) $this->get('/admin/people')->assertOk()->getContent();
        $nobodyCovered = (string) $this->get('/admin/people')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<thead>.*?</thead>#s', $full, $head));
        $this->assertMatchesRegularExpression('#Display name</th>\s*<th scope="col">Legal name</th>\s*<th scope="col">Plan</th>\s*<th scope="col">Paid through</th>\s*<th scope="col">Status</th>#', $head[0] ?? '', 'The plan and the day stand between the name and the standing.');
        $this->assertStringContainsString('<td data-label="Plan">Sample plan</td>', $full);
        $this->assertStringContainsString('<td data-label="Paid through">'.$paidThrough->format('j M Y').'</td>', $full);
        $this->assertStringContainsString('<td data-label="Plan"></td>', $full, 'A person no membership covers has an empty plan.');
        $this->assertStringContainsString('<td data-label="Paid through"></td>', $full);
        $this->assertStringNotContainsString('<th scope="col">Plan</th>', $nobodyCovered, 'No column where nobody on the page has a membership.');
        $this->assertStringNotContainsString('<th scope="col">Paid through</th>', $nobodyCovered);
        $this->assertStringNotContainsString('table-responsive', $full, 'The table stacks on a phone, as the kit narrows it.');
    }

    public function test_an_empty_list_says_so_and_offers_the_one_thing_to_do(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersPersonCreate);
        $this->api->always('GET', self::PEOPLE, 200, self::page([]));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([]));

        $matching = $this->get('/admin/people?status=lapsed')->assertOk();
        $none = $this->get('/admin/people')->assertOk();

        $matching->assertSee('data-testid="noPeople"', false)->assertSee('No results.')->assertSee('href="http://localhost/admin/people" data-mh-target="listBar listResults">Show everyone</a>', false);
        $none->assertSee('Nobody is on record yet.')->assertSee('href="http://localhost/admin/people/new" data-testid="addFirstPerson">Add the first person</a>', false)->assertDontSee('Show everyone');
    }

    public function test_new_person_is_the_persons_details_section_empty_on_a_page_with_back_alone_and_create(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonCreate);
        $this->api->always('GET', '/api/v1/profileFields', 200, self::page([]));
        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $list = $this->get('/admin/people')->assertOk();
        $page = $this->get('/admin/people/new')->assertOk()->assertHeader('Cache-Control', 'no-store, private');

        $list->assertSee('href="http://localhost/admin/people/new" data-testid="newPerson">New person</a>', false);
        $html = (string) $page->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $this->assertStringNotContainsString('data-mh-modal-body', $html, 'It is no modal.');
        $head = $document->querySelector('[data-testid="recordHead"]');
        $this->assertNotNull($head);
        $this->assertSame('New person', trim((string) $head->querySelector('h1')?->textContent));
        $back = $head->querySelector('[data-testid="back"]');
        $this->assertSame('http://localhost/admin/people', $back?->getAttribute('href'));
        $this->assertSame('Back to People', $back->getAttribute('title'), 'Back says where it leads.');
        $create = $head->querySelector('[data-testid="save"]');
        $this->assertNotNull($create);
        $this->assertSame('Create', trim((string) $create->textContent));
        $this->assertSame('personForm', $create->getAttribute('form'));
        $this->assertFalse($create->hasAttribute('disabled'), 'Create can be pressed from the start.');
        foreach (['more', 'discard', 'previous'] as $absent) {
            $this->assertNull($head->querySelector('[data-testid="'.$absent.'"]'), 'No '.$absent.'.');
        }
        $this->assertNull($head->querySelector('a[href^="#"]'), 'One section: the head draws no links.');
        $form = $document->getElementById('personForm');
        $this->assertSame('http://localhost/admin/people', $form?->getAttribute('action'));
        $this->assertTrue($form->hasAttribute('data-mh-page'), 'Its answer is another address, so it is sent as a page.');
        $this->assertNotNull($form->querySelector('[data-testid="sectionDetails"]'), 'The person\'s Details section.');
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html));
        $names = array_values(array_filter(array_map(static fn (Element $field): string => (string) $field->getAttribute('name'), iterator_to_array($form->querySelectorAll('input:not([type="hidden"]), select, textarea'))), static fn (string $name): bool => $name !== ''));
        $this->assertSame(['legalName', 'displayName', 'dateOfBirth', 'email', 'phone', 'postalAddress[lines][0]', 'postalAddress[lines][1]', 'postalAddress[city]', 'postalAddress[region]', 'postalAddress[postalCode]', 'postalAddress[country]', 'emergencyContact[name]', 'emergencyContact[phone]', 'emergencyContact[relationship]', 'note', 'photo', 'privatePhoto'], $names, 'What the form sends, the note, the photo and the private photo, each as the person\'s page asks it.');
        $this->assertSame('guardianPersonId', $form->querySelector('[data-mh-guardian-id]')?->getAttribute('name'), 'The guardian is sent with it.');
        $this->assertTrue($document->getElementById('create-legalName')?->hasAttribute('required'), 'The legal name is asked.');
        foreach (['name="_method"', 'name="etag"', 'type="password"', 'data-testid="personDates"', 'data-testid="newPersonLine">They get no sign-in. One can be given from their page.</p>\n        @'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        $this->assertNull($form->querySelector('form'), 'No form inside its form.');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_new_persons_fields_and_create_are_drawn_disabled_for_a_person_who_may_not_make_one(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->always('GET', '/api/v1/profileFields', 200, self::page([]));

        $page = $this->get('/admin/people/new')->assertOk();

        self::assertControlDisabled($page, 'save');
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $this->assertSame('Create', trim((string) $document->querySelector('[data-testid="save"]')?->firstChild?->textContent));
        foreach (['legalName', 'displayName', 'dateOfBirth', 'email', 'phone', 'postalAddress[city]', 'emergencyContact[name]'] as $field) {
            $input = $document->querySelector('#personForm [name="'.$field.'"]');
            $this->assertNotNull($input, $field.' is drawn, never left out.');
            $this->assertTrue($input->hasAttribute('disabled'), $field.' is drawn disabled.');
        }
        $page->assertSee(NoPermission::WORDS);
    }

    public function test_a_new_person_refused_comes_back_to_its_page_with_what_was_typed_and_created_goes_to_their_page(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonCreate);
        $this->api->always('GET', '/api/v1/profileFields', 200, self::page([]));
        $this->api->respond('POST', self::PEOPLE, 400, self::refusal('invalidArgument', 'Some of what was entered needs another look.', ['legalName' => 'Give the person a name.']));
        $this->api->respond('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER), 'possibleDuplicates' => []]);

        $this->from('/admin/people/new')->post('/admin/people', ['legalName' => ' ', 'phone' => '+15555550123', 'idempotencyKey' => str_repeat('ab', 16)])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/people/new');
        $again = (string) $this->get('/admin/people/new')->assertOk()->getContent();
        $created = $this->from('/admin/people/new')->post('/admin/people', ['legalName' => 'New Person', 'idempotencyKey' => str_repeat('cd', 16)]);

        $this->assertMatchesRegularExpression('#<div class="mh-record__refusal" data-testid="detailsRefused">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="invalidArgument">#', $again);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="create-legalName"/', $again, 'The refusal stands at its field.');
        $this->assertStringContainsString('Give the person a name.', $again);
        $this->assertStringContainsString('value="+15555550123"', $again, 'What was typed is put back.');
        $this->assertStringContainsString('data-mh-record-changed', $again, 'The head starts with its changes not saved.');
        $created->assertStatus(303)->assertRedirect('http://localhost/admin/people/'.self::OTHER);
        $this->assertNull(session(AdminFeedback::DONE), 'Create leads to the person\'s page, which says they are on the roll.');
        $calls = $this->api->callsTo('POST', self::PEOPLE);
        $this->assertCount(2, $calls);
        $this->assertSame([str_repeat('ab', 16), str_repeat('cd', 16)], array_map(static fn (array $call): ?string => $call['headers']['Idempotency-Key'] ?? null, $calls), 'Each press sends its form\'s key.');
    }

    public function test_new_person_stands_in_headed_groups_each_field_as_wide_as_what_goes_in_it_with_the_guardian_drawn_for_script_off(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonCreate, PermissionKey::MembersPersonEdit, PermissionKey::MembersGuardianCreate);
        $this->api->always('GET', '/api/v1/profileFields', 200, self::page([]));

        $page = $this->get('/admin/people/new')->assertOk();
        $html = (string) $page->getContent();
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $page->assertSeeInOrder(['data-testid="details"', 'Who they are', 'data-testid="contact"', 'How to reach them', 'data-testid="emergencyContact"', 'Emergency contact', 'data-testid="guardianGroup"', 'Guardian', 'data-testid="photoGroup"', 'data-testid="whatHappensNext"', 'What happens next'], false);
        $widths = ['create-legalName' => 'long', 'create-displayName' => 'long', 'create-dateOfBirth' => 'short', 'create-email' => 'long', 'create-phone' => 'medium', 'create-postalAddress-lines-0' => 'long', 'create-postalAddress-city' => 'medium', 'create-postalAddress-region' => 'short', 'create-postalAddress-postalCode' => 'short', 'create-postalAddress-country' => 'short', 'create-emergencyContact-name' => 'medium', 'create-emergencyContact-phone' => 'medium', 'create-emergencyContact-relationship' => 'medium'];
        foreach ($widths as $id => $width) {
            $this->assertStringContainsString('mh-field--'.$width, (string) $document->getElementById($id)?->parentElement?->getAttribute('class'), $id.' is '.$width.'.');
        }
        foreach (['create-postalAddress-city', 'create-emergencyContact-name', 'create-email'] as $id) {
            $this->assertStringContainsString('mh-field-row', (string) $document->getElementById($id)?->parentElement?->parentElement?->getAttribute('class'), $id.' shares a row with the fields that belong with it.');
        }
        $guardian = $document->querySelector('[data-testid="guardianGroup"]');
        $this->assertNotNull($guardian);
        $this->assertTrue($guardian->hasAttribute('data-mh-minor-only'), 'The script shows it only for a person under 18.');
        $this->assertFalse($guardian->hasAttribute('hidden'), 'With script off it stands.');
        $this->assertSame('For a person under 18. An existing person; for a new guardian, add them first, then come back.', trim((string) preg_replace('/\s+/', ' ', (string) $guardian->querySelector('[data-testid="guardianLine"]')?->textContent)));
        $this->assertSame('http://localhost/admin/people/new/guardian', $guardian->querySelector('[data-testid="findGuardian"]')?->getAttribute('href'), 'Find a person opens the search of the roll.');
        $this->assertSame(1, preg_match('#<script src="/assets/newPerson\.js\?v=\d+" defer></script>#', $html));
        $this->assertSame('Assign a membership and the orientation on the next screen, after Create.', trim((string) $document->querySelector('[data-testid="whatHappensNextOpens"]')?->textContent));
    }

    public function test_the_photo_chosen_and_the_guardian_named_are_sent_after_the_person_is_made(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonCreate, PermissionKey::MembersPersonEdit, PermissionKey::MembersGuardianCreate);
        $this->api->respond('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER, ['displayName' => 'Young Sample']), 'possibleDuplicates' => []]);
        $this->api->respond('PUT', self::PEOPLE.'/'.self::OTHER.'/photo', 200, self::person(self::OTHER, ['photoUrl' => ContractAnswers::PHOTO_URL]));
        $this->api->respond('POST', self::PEOPLE.'/'.self::OTHER.'/guardians', 201, ['id' => self::ME, 'etag' => '"r3d272cd999f2a4b7e108d67ca07e6228"', 'name' => 'Found Adult']);

        $this->from('/admin/people/new')->post('/admin/people', ['legalName' => 'Young Sample', 'dateOfBirth' => self::on('-12 years'), 'guardianPersonId' => self::ME, 'idempotencyKey' => str_repeat('ef', 16),
            'photo' => UploadedFile::fake()->createWithContent('photo.png', "\x89PNG\r\n\x1a\nportrait")])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/people/'.self::OTHER);

        $made = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET')));
        $this->assertSame(['POST '.self::PEOPLE, 'PUT '.self::PEOPLE.'/'.self::OTHER.'/photo', 'POST '.self::PEOPLE.'/'.self::OTHER.'/guardians'], $made, 'The person is made, then the photo is set, then the guardian is added.');
        $this->assertSame(self::PERSON_TAG, $this->api->callsTo('PUT', self::PEOPLE.'/'.self::OTHER.'/photo')[0]['headers']['If-Match'] ?? null, 'The photo is sent with the tag the new record carries.');
        $this->assertSame(['guardianPersonId' => self::ME], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/guardians')[0]['body']);
        $this->assertNull(session(AdminFeedback::DONE));
    }

    public function test_a_new_person_asks_the_organizations_fields_the_note_and_the_private_photo_and_create_sends_each(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonCreate, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonNoteEdit, PermissionKey::MembersPrivatePhotoEdit);
        $this->api->respond('GET', '/api/v1/profileFields', 200, self::page([['key' => 'shirt', 'etag' => '"r82c812250e799e697f421529fc8da0a1"', 'name' => 'Shirt size', 'type' => 'text', 'choices' => null, 'visibility' => 'profile', 'inWebsiteDirectory' => false, 'createdAt' => self::at('-30 days'), 'updatedAt' => self::at('-30 days')]]));

        $html = (string) $this->get('/admin/people/new')->assertOk()->getContent();
        foreach (['name="profileFields[shirt][value]"', 'data-testid="personNote"', 'data-testid="privatePhotoGroup"'] as $asked) {
            $this->assertStringContainsString($asked, $html);
        }
        $this->assertStringNotContainsString('data-testid="privatePhotoGroupNoPermission"', $html);

        $this->api->respond('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER), 'possibleDuplicates' => []]);
        $this->api->respond('PUT', self::PEOPLE.'/'.self::OTHER.'/privatePhoto', 200, self::person(self::OTHER, ['etag' => '"r11111111111111111111111111111111"']));
        $this->api->respond('PUT', self::PEOPLE.'/'.self::OTHER.'/profileFields', 200, self::person(self::OTHER, ['etag' => '"r22222222222222222222222222222222"']));

        $this->from('/admin/people/new')->post('/admin/people', ['legalName' => 'New Person', 'idempotencyKey' => str_repeat('ef', 16),
            'drawn' => ['profileFields' => ['shirt' => ['type' => 'text', 'value' => '']], 'note' => ''], 'profileFields' => ['shirt' => ['type' => 'text', 'value' => 'M']], 'note' => "Prefers texts.\r\nAsk first.",
            'privatePhoto' => UploadedFile::fake()->createWithContent('private.png', "\x89PNG\r\n\x1a\nportrait")])
            ->assertStatus(303)->assertRedirect('http://localhost/admin/people/'.self::OTHER);

        $made = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET')));
        $this->assertSame(['POST '.self::PEOPLE, 'PUT '.self::PEOPLE.'/'.self::OTHER.'/privatePhoto', 'PUT '.self::PEOPLE.'/'.self::OTHER.'/profileFields'], $made);
        $this->assertSame("Prefers texts.\nAsk first.", $this->api->callsTo('POST', self::PEOPLE)[0]['body']['note'] ?? null, 'The note goes with the person.');
        $this->assertSame('"r11111111111111111111111111111111"', $this->api->callsTo('PUT', self::PEOPLE.'/'.self::OTHER.'/profileFields')[0]['headers']['If-Match'] ?? null, 'Each with the tag the call before answered.');
        $this->assertSame([['fieldKey' => 'shirt', 'value' => 'M']], $this->api->callsTo('PUT', self::PEOPLE.'/'.self::OTHER.'/profileFields')[0]['body']['values'] ?? null);
    }

    public function test_the_persons_page_leads_with_its_actions_and_a_refused_suspension_opens_its_box_again_with_the_reason(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonSuspend, PermissionKey::MembersPersonReinstate, PermissionKey::MembersSecondFactorReset, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->always('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'To Suspend', 'secondFactorSetUp' => true, 'status' => 'good', 'memberships' => []]));
        $this->api->respond('POST', self::PEOPLE.'/'.self::OTHER.'/suspend', 400, self::refusal('invalidArgument', 'Some of what was entered needs another look.', ['reason' => 'Say why.']));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $this->from('/admin/people/'.self::OTHER)->post('/admin/people/'.self::OTHER.'/suspension', ['reason' => 'Kept words', 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost/admin/people/'.self::OTHER);
        $refused = (string) $this->get('/admin/people/'.self::OTHER)->assertOk()->getContent();

        $page->assertSeeInOrder(['<h1 class="page-title">To Suspend</h1>', 'Good', 'data-testid="more"', 'Reset second factor', 'data-testid="suspend"', 'data-testid="sectionOverview"', 'data-testid="memberships"', 'data-testid="sectionDetails"', 'data-testid="details"'], false);
        $page->assertSee('Suspend To Suspend?')->assertSee('action="http://localhost/admin/people/'.self::OTHER.'/suspension"', false);
        $this->assertDoesNotMatchRegularExpression('#id="suspend" data-mh-confirm-action\s+data-testid="suspend"\s+open#', (string) $page->getContent());
        $this->assertMatchesRegularExpression('#id="suspend" data-mh-confirm-action\s+data-testid="suspend"\s+open\s*>#', $refused, 'The box is drawn open, so the field the API named is seen.');
        $this->assertStringContainsString('>Kept words</textarea>', $refused);
        $this->assertStringContainsString('Say why.', $refused);
        $page->assertSee('data-testid="noMemberships"', false)->assertDontSee('data-bs-toggle', false);
    }

    public function test_a_later_page_of_people_is_asked_with_its_cursor_as_the_cursor(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView);
        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person(self::OTHER)]));

        $this->get('/admin/people?cursor=pageTwo&hasSignIn=yes')->assertOk();

        $this->assertSame(['hasSignIn' => 'true', 'cursor' => 'pageTwo', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
    }

    public function test_a_search_the_api_refuses_is_shown_above_the_list_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView);
        $this->api->respond('GET', self::PEOPLE, 400, self::refusal('invalidArgument', 'A search is at least two letters.', ['search' => 'Type at least two letters.']));

        $this->get('/admin/people?search=a')->assertStatus(400)->assertSee('A search is at least two letters.')->assertSee('data-testid="listBar"', false);

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'));
    }

    public function test_the_list_draws_every_act_disabled_for_a_person_who_may_only_list_and_read_people(): void
    {
        foreach ([[self::person(self::OTHER)], []] as $people) {
            $this->assertControlsDisabledNotLeftOut('/admin/people', [PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView], function () use ($people): void {
                $this->api->respond('GET', self::PEOPLE, 200, self::page($people));
                $this->api->always('GET', '/api/v1/plans', 200, self::page([]));
                $this->api->always('GET', '/api/v1/programs', 200, self::page([]));
            }, ['showChoices-planId', 'showChoices-completedProgramId', 'showChoices-notCompletedProgramId']);
        }
    }

    public function test_the_list_is_not_offered_to_a_person_who_may_not_list_people_and_the_api_refuses_it(): void
    {
        $this->holding(PermissionKey::SystemTaskMineEdit, PermissionKey::SystemTaskMineResolve, PermissionKey::SystemTaskMineView);
        $this->api->respond('GET', self::PEOPLE, 403, self::refusal('permissionMissing', 'You may not list people.'));

        $response = $this->get('/admin/people')->assertForbidden();

        $response->assertSee('aria-disabled="true" title="'.NoPermission::WORDS.'"><span class="nav-link-title">People</span>', false);
        $response->assertSee('You may not list people.');
        self::assertControlDisabled($response, 'newPerson');
    }

    public function test_a_new_person_is_sent_as_typed_and_their_page_warns_of_the_people_they_look_like(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonMerge);
        $this->api->respond('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER), 'possibleDuplicates' => [['id' => self::THIRD, 'etag' => '"rf79ca34e1874e6846b02670dff991fb9"', 'name' => 'Looks Alike']]]);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER));

        $this->post('/admin/people', [
            'legalName' => 'New Person Legal',
            'displayName' => 'New Person',
            'email' => 'new@example.org',
            'phone' => '',
            'dateOfBirth' => self::on('-20 years'),
            'postalAddress' => ['lines' => ['1 Sample Street', '', ''], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => '', 'phone' => '', 'relationship' => ''],
        ])->assertStatus(303)->assertRedirect('http://localhost/admin/people/'.self::OTHER);

        $this->assertSame([
            'legalName' => 'New Person Legal',
            'displayName' => 'New Person',
            'email' => 'new@example.org',
            'phone' => null,
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => null,
            'dateOfBirth' => self::on('-20 years'),
        ], $this->api->callsTo('POST', self::PEOPLE)[0]['body']);
        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $page->assertSee('data-testid="looksLike"', false)->assertSee('Looks Alike');
        $page->assertSee('href="http://localhost/admin/people/'.self::THIRD.'/merges/'.self::OTHER.'"', false);
    }

    public function test_a_new_person_whose_answer_cannot_be_read_says_it_may_have_gone_through_and_never_to_try_again(): void
    {
        $this->holding(PermissionKey::MembersPersonCreate);
        $this->api->respondOutsideTheContract('POST', self::PEOPLE, 201, ['person' => self::person(self::OTHER)]);

        $page = $this->post('/admin/people', ['legalName' => 'New Person']);

        $page->assertStatus(500)->assertSee('data-testid="errorPage"', false)->assertSee('may have gone through');
        $this->assertStringNotContainsStringIgnoringCase('try again', (string) $page->getContent());
        $this->assertCount(1, $this->api->callsTo('POST', self::PEOPLE));
    }

    public function test_a_refused_new_person_comes_back_with_the_field_marked_and_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPersonCreate);
        $this->api->always('GET', '/api/v1/profileFields', 200, self::page([]));
        $this->api->respond('POST', self::PEOPLE, 400, self::refusal('invalidArgument', 'Some of what was entered needs another look.', ['email' => 'This is not an email address.']));

        $this->post('/admin/people', ['legalName' => 'Kept Name', 'email' => 'not an address'])->assertRedirect('http://localhost/admin/people/new');
        $page = $this->get('/admin/people/new')->assertOk();

        $page->assertSee('This is not an email address.')->assertSee('value="Kept Name"', false)->assertSee('value="not an address"', false);
        $this->assertMatchesRegularExpression('/class="form-control is-invalid" id="create-email"/', (string) $page->getContent());
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_persons_page_shows_only_the_fields_the_api_answers(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, ['id' => self::OTHER, 'etag' => '"r7f2646f5cebe566c4648782b549daea1"', 'displayName' => 'Name Only']);

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $page->assertSee('Name Only')->assertSee('data-testid="details"', false);
        foreach (['<dt>Email</dt>', 'data-testid="legalNameLine"', 'Date of birth', 'Sign-in email', 'Suspended', '<dt>Created</dt>', 'data-testid="guardians"', '>Messages</a>'] as $absent) {
            $page->assertDontSee($absent, false);
        }
        self::assertControlDisabled($page, 'save');
        $this->assertSame(['/api/v1/tokens/current', '/api/v1/organization', self::PEOPLE.'/'.self::OTHER], array_column($this->api->calls, 'path'), 'Nothing beside the record and what every page reads (who is signed in, with what they may do, and the organization) is asked of a person who may not see it.');
    }

    public function test_a_persons_page_is_headed_by_the_display_name_with_the_legal_name_under_it_only_where_the_two_differ(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'Sam Sample', 'legalName' => 'Samira Sample-Legal']));
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'Sam Sample', 'legalName' => 'Sam Sample']));

        $differ = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $same = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $differ->assertSeeInOrder(['<h1', 'Sam Sample', '</h1>', 'data-testid="legalNameLine">Legal name: Samira Sample-Legal</span>'], false);
        $same->assertSee('Sam Sample')->assertDontSee('data-testid="legalNameLine"', false)->assertDontSee('Legal name:');
    }

    public function test_a_persons_page_shows_each_part_the_person_may_see(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::SystemRoleView, PermissionKey::SystemRoleMineView, PermissionKey::MessagesMessageView, PermissionKey::MessagesMessageMineView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $person = self::PEOPLE.'/'.self::OTHER;
        $this->api->respond('GET', $person, 200, self::person(self::OTHER, [
            'householdId' => 'HouseHou',
            'suspended' => true,
            'suspension' => ['reason' => 'Left the door propped open.', 'suspendedAt' => self::at('-3 days'), 'suspendedBy' => ['id' => self::ME, 'etag' => '"r3d272cd999f2a4b7e108d67ca07e6228"', 'name' => 'Sample Admin']],
            'household' => ['id' => 'HouseHou', 'etag' => '"ref1ddca45c4cbfc8918b88d485b568e2"', 'payer' => ['id' => self::THIRD, 'etag' => '"rf79ca34e1874e6846b02670dff991fb9"', 'name' => 'The Payer'], 'people' => [['id' => self::OTHER, 'etag' => '"r7f2646f5cebe566c4648782b549daea1"', 'name' => 'Sample Person'], ['id' => self::THIRD, 'etag' => '"rf79ca34e1874e6846b02670dff991fb9"', 'name' => 'The Payer']], 'plan' => null],
            'roles' => [A::roleGrant('holding', 'other', 'Sample Person', 'front', 'Sample front desk role')],
            'memberships' => [self::membership('MemberMe')],
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => 'Sister'],
            'included' => new \stdClass,
            'includable' => ['messages'],
            'includeWaiting' => [],
        ]));

        $this->api->respond('GET', '/api/v1/roles', 200, A::list([A::role('front', 'Sample front desk role', ['members.person.view'])]));
        $this->api->always('GET', '/api/v1/permissions', 200, A::list(A::catalogue()));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $page->assertSee('Left the door propped open.')->assertSee('The Payer')->assertSee('Sample front desk role');
        $page->assertSeeInOrder(['>Date of birth</label>', '>Created</dt>', '>Last updated</dt>', '>Email</label>', 'value="sample@example.org"', '>Phone</label>', 'value="+15555550100"', 'value="1 Sample Street"', 'value="Sampleton"', 'value="SR"', 'value="00000"', 'value="Kin Sample"', 'value="+15555550199"', 'value="Sister"'], false);
        $page->assertSee('href="http://localhost/admin/people/'.self::OTHER.'/memberships/new" data-mh-modal data-mh-page data-testid="assignMembership">Assign membership</a>', false);
        $page->assertSee('Show ended memberships');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/households/HouseHou'), 'The household comes with the person\'s record.');
        $this->assertSame([], $this->api->callsTo('GET', $person.'/memberships'), 'So do the memberships not ended.');
        $this->assertSame([], $this->api->callsTo('GET', $person.'/roleGrants'), 'So do the roles they hold.');
        $this->assertSame(['include' => 'agreements,identityChecks,affiliations,messages,recurringItems,requirements,certificationHoldings,accessCards,badgeEnrollments,registrations,noShows,registrationBlocks,violations'], $this->api->callsTo('GET', $person)[0]['query'], 'The messages come with the person, for the Messages section.');
        $page->assertSeeInOrder(['data-testid="sectionMessages"', 'data-testid="messages"', 'This could not be read just now.'], false)->assertDontSee('Contact details');
        self::assertNothingInline($page);
    }

    public function test_a_person_not_found_is_the_apis_refusal_with_its_status(): void
    {
        $this->holding(PermissionKey::MembersPersonView);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 404, self::refusal('notFound', 'That was not found.'));

        $this->get('/admin/people/'.self::OTHER)->assertNotFound()->assertSee('That was not found.')->assertDontSee('A developer message');
    }

    public function test_the_details_section_is_the_pages_one_form_with_the_two_names_the_date_of_birth_and_the_contact_details_and_what_it_was_drawn_with(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit, PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit, PermissionKey::MembersPersonNoteView, PermissionKey::MembersPersonNoteEdit);
        $contact = ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => 'Sister'];
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['emergencyContact' => $contact]));
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER.'/note', 200, ['personId' => self::OTHER, 'etag' => '"r6f1ed002ab5595859014ebf0951522d9"', 'text' => null, 'updatedAt' => null]);

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();

        $details = InPlace::part((string) $page->getContent(), 'personDetails');
        $page->assertSee('form="personForm" id="personHeadSave" data-mh-record-save data-testid="save">Save</button>', false)->assertDontSee('data-testid="editDetails"', false)->assertDontSee('data-mh-modal-body', false);
        $this->assertMatchesRegularExpression('#<form id="personForm"[^>]*action="http://localhost/admin/people/'.self::OTHER.'"[^>]*enctype="multipart/form-data"#', $details);
        $this->assertStringContainsString('<input type="hidden" name="_method" value="PATCH">', $details);
        $page->assertSeeInOrder(['>Legal name</label>', 'As your government ID shows it.', '>Display name</label>', 'What other people see.', '>Date of birth</label>', '>Email</label>', '>Phone</label>', 'Address', 'Address line 1', 'Address line 2', 'City', 'State or region', 'Postal code', 'Country', 'Emergency contact', '>Name</label>', '>Phone</label>', '>Relationship</label>'], false);
        $page->assertDontSee('Address line 3')->assertDontSee('Imported');
        $this->assertSame(0, preg_match_all('/<(input|select|textarea)\b[^>]*\sdisabled\b/', $details), 'No field is drawn disabled.');
        $page->assertSee('name="drawn[legalName]" value="Sample Person"', false)->assertSee('name="drawn[displayName]" value="Sample Person"', false)->assertSee('name="drawn[dateOfBirth]" value="'.self::on('-34 years').'"', false);
        $page->assertSee('name="drawn[email]" value="sample@example.org"', false)->assertSee('name="drawn[emergencyContact][relationship]" value="Sister"', false);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_the_form_offers_only_what_the_caller_may_change_and_draws_what_the_import_keeps_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['inChargeElsewhere' => true, 'postalAddress' => ['lines' => ['1 Sample Street', 'Unit 2', 'Floor 3'], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US']]));

        $page = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $html = (string) $page->getContent();

        $this->assertMatchesRegularExpression('#id="details-legalName"\s+name="legalName"\s+value="Sample Person"[^>]*disabled#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="details-displayName"[^>]*disabled#', $html, 'The display name, which the import does not bring, is entered here.');
        $this->assertMatchesRegularExpression('#id="details-email"\s+name="email"\s+value="sample@example.org"[^>]*disabled#', $html);
        $this->assertMatchesRegularExpression('#id="details-phone"\s+name="phone"[^>]*disabled#', $html);
        $this->assertSame(4, substr_count($html, '>Imported</div>'), 'The legal name, the date of birth, the email address and the phone are marked Imported.');
        $page->assertDontSee('name="drawn[legalName]"', false)->assertDontSee('name="drawn[email]"', false)->assertSee('Address line 3');
        $this->assertMatchesRegularExpression('#name="dateOfBirth"[^>]*disabled#', $html, 'The date of birth the caller may correct is drawn, disabled where the import keeps it.');
        $this->assertDoesNotMatchRegularExpression('#name="postalAddress\[city\]"[^>]*disabled#', $html, 'The postal address is still entered here.');
    }

    public function test_a_caller_who_may_only_change_the_contact_details_changes_the_display_name_and_not_the_legal_name(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['dateOfBirth' => null]));

        $html = (string) $this->get('/admin/people/'.self::OTHER)->assertOk()->assertDontSee('name="dateOfBirth"', false)->assertSee('name="email"', false)->getContent();

        $this->assertMatchesRegularExpression('#id="details-legalName"[^>]*disabled#', $html);
        $this->assertDoesNotMatchRegularExpression('#id="details-displayName"[^>]*disabled#', $html);
    }

    public function test_a_save_sends_the_legal_name_then_the_display_name_and_the_date_of_birth_with_the_contact_details_each_only_where_it_changed(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit, PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->respond('PUT', $path.'/legalName', 200, self::person(self::OTHER, ['legalName' => 'Right Name', 'etag' => self::NAMED]));
        $this->api->respond('PATCH', $path, 200, self::person(self::OTHER));
        $this->api->respond('PATCH', $path, 200, self::person(self::OTHER));
        $address = ['lines' => ['', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''];
        $contact = ['name' => '', 'phone' => '', 'relationship' => ''];
        $drawn = ['legalName' => 'Sample Person', 'displayName' => 'Sample Person', 'dateOfBirth' => '2000-01-02', 'email' => 'sample@example.org', 'phone' => '+15555550100', 'postalAddress' => $address, 'emergencyContact' => $contact];

        $this->patch('/admin/people/'.self::OTHER, [...$drawn, 'drawn' => $drawn, 'etag' => self::PERSON_TAG])->assertSessionHas('admin.done', 'Nothing changed');
        $this->patch('/admin/people/'.self::OTHER, [...$drawn, 'legalName' => 'Right Name', 'dateOfBirth' => '', 'phone' => '+15555550123', 'drawn' => $drawn, 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)->assertSessionHas('admin.done', 'Person saved');
        $this->patch('/admin/people/'.self::OTHER, [...$drawn, 'displayName' => 'Sam', 'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => ''], 'drawn' => $drawn, 'etag' => self::PERSON_TAG])
            ->assertSessionHas('admin.done', 'Person saved');

        $order = array_map(static fn (array $call): string => $call['method'].' '.$call['path'], array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET')));
        $this->assertSame(['PUT '.$path.'/legalName', 'PATCH '.$path, 'PATCH '.$path], $order, 'The form drawn and saved unchanged calls nothing.');
        $this->assertSame(['legalName' => 'Right Name'], $this->api->callsTo('PUT', $path.'/legalName')[0]['body'], 'The legal name is set by setPersonLegalName.');
        $this->assertSame(['phone' => '+15555550123', 'dateOfBirth' => null], $this->api->callsTo('PATCH', $path)[0]['body'], 'A date of birth left empty is none on record, sent with the change; the parts typed as drawn are left as they are now, someone else\'s change to them included.');
        $this->assertSame(['displayName' => 'Sam', 'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199']], $this->api->callsTo('PATCH', $path)[1]['body'], 'The display name is changed by changePerson, and the legal name typed as drawn is not sent.');
        $tags = array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, array_values(array_filter($this->api->calls, static fn (array $call): bool => $call['method'] !== 'GET')));
        $this->assertSame([self::PERSON_TAG, self::NAMED, self::PERSON_TAG], $tags, 'The first save goes with the tag the form was drawn with, and each after it with the tag the one before it answered.');
    }

    public function test_the_first_refusal_stops_the_rest_and_comes_back_to_the_form_saying_some_changes_were_saved_and_the_rest_is_to_be_sent_again(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit, PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit);
        $path = self::PEOPLE.'/'.self::OTHER;
        $form = '/admin/people/'.self::OTHER;
        $this->api->respond('PUT', $path.'/legalName', 200, self::person(self::OTHER, ['legalName' => 'Right Name']));
        $this->api->respond('PATCH', $path, 400, self::refusal('invalidArgument', 'Some of what was entered needs another look.', ['dateOfBirth' => 'A date of birth is in the past.']));
        $this->api->respond('PUT', $path.'/legalName', 422, self::refusal('inChargeElsewhere', 'The import source is in charge of the name.'));
        $this->api->always('GET', $path, 200, self::person(self::OTHER, ['legalName' => 'Right Name']));
        $drawn = ['legalName' => 'Sample Person', 'dateOfBirth' => '2000-01-02', 'email' => 'sample@example.org', 'phone' => '+15555550100'];

        $shirt = static fn (string $size): array => ['shirt' => ['type' => 'text', 'value' => $size]];
        $this->patch('/admin/people/'.self::OTHER, [...$drawn, 'legalName' => 'Right Name', 'dateOfBirth' => self::on('+1 year'), 'phone' => '+15555550123', 'profileFields' => $shirt('M'), 'drawn' => [...$drawn, 'profileFields' => $shirt('')], 'etag' => self::PERSON_TAG], [RespondToModal::HEADER => '1'])
            ->assertRedirect('http://localhost'.$form);
        $again = $this->get($form)->assertOk();
        $this->patch('/admin/people/'.self::OTHER, [...$drawn, 'legalName' => 'Another', 'drawn' => $drawn, 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost'.$form);
        $nameRefused = $this->get($form)->assertOk();

        $this->assertSame(['phone' => '+15555550123', 'dateOfBirth' => self::on('+1 year')], $this->api->callsTo('PATCH', $path)[0]['body'], 'The date of birth goes with the contact details, in the one change refused.');
        $this->assertSame([], $this->api->callsTo('PUT', $path.'/profileFields'), 'The fields the organization defines are not sent after a refusal.');
        $again->assertSee('data-testid="othersSaved">Some changes were saved. Save again to send the rest.</div>', false)->assertSee('A date of birth is in the past.')->assertSee('data-testid="detailsRefused"', false);
        $again->assertSee('value="'.self::on('+1 year').'"', false)->assertSee('value="+15555550123"', false)->assertSee('name="drawn[legalName]" value="Right Name"', false);
        $this->assertMatchesRegularExpression('#class="form-control is-invalid" id="details-dateOfBirth"#', (string) $again->getContent());
        $nameRefused->assertSee('The import source is in charge of the name.')->assertDontSee('data-testid="othersSaved"', false);
        $this->assertCount(1, $this->api->callsTo('PATCH', $path), 'The second save changed nothing the person\'s change sends.');
    }

    public function test_a_save_over_a_person_changed_since_the_page_read_them_is_refused_whole_and_comes_back_with_what_was_typed_and_the_tag_sent(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $path = self::PEOPLE.'/'.self::OTHER;
        $page = '/admin/people/'.self::OTHER;
        $this->api->respond('PATCH', $path, 412, self::refusal('changedSinceRead', 'Someone changed this person since you opened the page. Look again and save.'));
        $this->api->always('GET', $path, 200, self::person(self::OTHER, ['etag' => '"r99999999999999999999999999999999"']));
        $drawn = ['displayName' => 'Sample Person', 'phone' => '+15555550100'];

        $this->from($page)->patch($page, [...$drawn, 'phone' => '+15555550123', 'drawn' => $drawn, 'etag' => self::PERSON_TAG])->assertRedirect('http://localhost'.$page);
        $again = $this->get($page)->assertOk();
        $form = InPlace::part((string) $again->getContent(), 'personDetails');

        $this->assertSame([self::PERSON_TAG], array_map(static fn (array $call): ?string => $call['headers']['If-Match'] ?? null, $this->api->callsTo('PATCH', $path)), 'The save goes with the tag the page was drawn with.');
        $this->assertStringContainsString('Someone changed this person since you opened the page.', $form, 'The refusal stands at the top of the form, in the server\'s words.');
        $this->assertStringContainsString('value="+15555550123"', $form, 'What was typed is kept.');
        $this->assertStringContainsString('name="etag" value="'.htmlspecialchars(self::PERSON_TAG, ENT_QUOTES).'"', $form, 'The form drawn again with nothing saved keeps the tag it was sent with, so a second press is refused again.');
        $again->assertSee('data-mh-record-changed', false);
        $again->assertSee('href="http://localhost'.$page.'" data-mh-target="'.ShowPerson::DETAILS.'"', false);
    }

    public function test_what_the_import_source_is_in_charge_of_is_not_sent_and_the_rest_is(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit, PermissionKey::MembersDateOfBirthEdit, PermissionKey::MembersLegalNameEdit);
        $path = self::PEOPLE.'/'.self::OTHER;
        $this->api->respond('PATCH', $path, 200, self::person(self::OTHER, ['inChargeElsewhere' => true]));

        $this->patch('/admin/people/'.self::OTHER, [
            'postalAddress' => ['lines' => ['1 Sample Street', ''], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199', 'relationship' => ''],
            'drawn' => ['postalAddress' => ['lines' => ['', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''], 'emergencyContact' => ['name' => '', 'phone' => '', 'relationship' => '']],
            'etag' => self::PERSON_TAG,
        ])->assertSessionHas('admin.done', 'Person saved');

        $this->assertSame([], $this->api->callsTo('PUT', $path.'/legalName'));
        $this->assertSame([
            'postalAddress' => ['lines' => ['1 Sample Street'], 'city' => 'Sampleton', 'region' => 'SR', 'postalCode' => '00000', 'country' => 'US'],
            'emergencyContact' => ['name' => 'Kin Sample', 'phone' => '+15555550199'],
        ], $this->api->callsTo('PATCH', $path)[0]['body'], 'The email address and the phone the import keeps are not sent.');
    }

    public function test_a_guardian_is_found_on_add_guardian_added_and_removed_from_the_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersGuardianCreate, PermissionKey::MembersGuardianDelete);
        $path = self::PEOPLE.'/'.self::OTHER;
        $find = '/admin/people/'.self::OTHER.'/guardians/new';
        $this->api->always('GET', $path, 200, self::person(self::OTHER, ['displayName' => 'Young Sample', 'guardians' => [['id' => self::THIRD, 'etag' => '"rf79ca34e1874e6846b02670dff991fb9"', 'name' => 'Grown Up', 'email' => 'grown@example.org', 'phone' => '+15555550142']]]));
        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person(self::ME, ['displayName' => 'Found Adult', 'email' => 'found@example.org']), self::person(self::OTHER, ['displayName' => 'Young Sample'])], 'moreFound'));
        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person('FoundFou', ['displayName' => 'Found Adult'])]));
        $this->api->respond('POST', $path.'/guardians', 201, ['id' => 'FoundFou', 'etag' => '"r98e0e3f7f77697bd3ec1f87589a04586"', 'name' => 'Found Adult']);
        $this->api->respond('POST', $path.'/guardians', 422, self::refusal('guardianNotAdult', 'A guardian is an adult on record.'));
        $this->api->respond('DELETE', $path.'/guardians/'.self::THIRD, 204);

        $card = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $empty = $this->get($find)->assertOk();
        $found = $this->get($find.'?search=found')->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/guardians', ['guardianPersonId' => self::ME, 'search' => 'found'])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)->assertSessionMissing('admin.done');
        $this->post('/admin/people/'.self::OTHER.'/guardians', ['guardianPersonId' => self::ME, 'search' => 'found'])->assertRedirect('http://localhost'.$find.'?search=found');
        $this->get($find.'?search=found&cursor=moreFound')->assertOk()->assertSee('A guardian is an adult on record.')->assertSee('data-code="guardianNotAdult"', false);
        $this->post('/admin/people/'.self::OTHER.'/guardians/'.self::THIRD.'/removal')->assertSessionMissing('admin.done');

        $card->assertSee('href="http://localhost'.$find.'" data-mh-modal data-mh-target="'.ShowPerson::GUARDIANS.'" data-testid="addGuardian">Add guardian</a>', false);
        $card->assertSee('grown@example.org')->assertSee('+15555550142')->assertSee('Remove Grown Up as a guardian?');
        $card->assertSee('id="removeGuardian-'.self::THIRD.'"', false)->assertSee('action="http://localhost/admin/people/'.self::OTHER.'/guardians/'.self::THIRD.'/removal"', false);
        $this->assertCount(2, $this->api->callsTo('GET', self::PEOPLE), 'The roll is searched only once something is typed.');
        $this->assertSame(['search' => 'found', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
        $this->assertSame(['search' => 'found', 'cursor' => 'moreFound', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[1]['query']);
        $empty->assertSee('data-mh-modal-body data-mh-modal-stays', false)->assertSee('<h1 class="mh-modal__title" id="personSearchTitle">Add guardian</h1>', false)->assertSee('Name or email')->assertSee('>Search</button>', false)->assertDontSee('data-testid="found"', false);
        $found->assertSee('Found Adult')->assertSee('found@example.org')->assertSee('name="guardianPersonId" value="'.self::ME.'"', false)->assertSee('>Add<span class="visually-hidden"> Found Adult</span></button>', false);
        $found->assertDontSee('name="guardianPersonId" value="'.self::OTHER.'"', false);
        $found->assertSee('href="http://localhost'.$find.'?search=found&amp;cursor=moreFound"', false);
        $this->assertCount(2, $this->api->callsTo('POST', $path.'/guardians'));
        $this->assertSame(['guardianPersonId' => self::ME], $this->api->callsTo('POST', $path.'/guardians')[0]['body']);
        $this->assertCount(1, $this->api->callsTo('DELETE', $path.'/guardians/'.self::THIRD));
        self::assertEveryFormCarriesTheToken($found);
        self::assertNothingInline($found);
    }

    public function test_add_guardian_opens_its_search_in_a_modal_whose_add_redraws_the_guardians_card(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersGuardianCreate, PermissionKey::MembersGuardianDelete);
        $path = self::PEOPLE.'/'.self::OTHER;
        $page = url('/admin/people/'.self::OTHER);
        $this->answerOtherSections(self::OTHER);
        $this->api->respond('GET', $path, 200, self::person(self::OTHER, ['displayName' => 'Young Sample', 'guardians' => []]));
        $this->api->respond('POST', $path.'/guardians', 201, ['id' => self::ME, 'etag' => '"r3d272cd999f2a4b7e108d67ca07e6228"', 'name' => 'Found Adult']);
        $this->api->respond('GET', $path, 200, self::person(self::OTHER, ['displayName' => 'Young Sample', 'guardians' => [['id' => self::ME, 'etag' => '"r3d272cd999f2a4b7e108d67ca07e6228"', 'name' => 'Found Adult']]]));

        $opener = $this->get('/admin/people/'.self::OTHER)->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/guardians', ['guardianPersonId' => self::ME, 'search' => 'found'], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $html = (string) $this->get('/admin/people/'.self::OTHER, InPlace::read(ShowPerson::GUARDIANS))->assertOk()->getContent();

        $opener->assertSee('data-mh-modal data-mh-target="'.ShowPerson::GUARDIANS.'" data-testid="addGuardian"', false);
        $this->assertStringContainsString('Found Adult', InPlace::part($html, 'personGuardians'));
        $this->assertStringNotContainsString('data-testid="done"', $html);
    }

    public function test_merge_records_finds_the_other_record_and_leads_to_the_page_that_compares_them(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersPersonMerge);
        $this->api->always('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'Kept One']));
        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person(self::THIRD, ['displayName' => 'Merged One']), self::person(self::OTHER, ['displayName' => 'Kept One'])]));

        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person(self::THIRD, ['displayName' => 'Merged One'])]));

        $page = $this->get('/admin/people/'.self::OTHER.'/merges/find?search=one')->assertOk();
        $typed = $this->post('/admin/people/'.self::OTHER.'/merges/find', ['search' => 'one'])->assertOk();

        $typed->assertSee('data-testid="foundPerson"', false)->assertSee('Merged One');
        $this->assertSame([], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/merges'), 'The combobox\'s typing reaches the picker, never the merge.');
        $page->assertSee('<h1 class="mh-modal__title" id="personSearchTitle">Merge records</h1>', false)->assertSee('Merged One');
        $page->assertSee('href="http://localhost/admin/people/'.self::OTHER.'/merges/'.self::THIRD.'" data-mh-combobox-act data-testid="reviewMerge">Review', false);
        $page->assertDontSee('/merges/'.self::OTHER.'"', false);
        $this->assertSame(['search' => 'one', 'limit' => '10', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', self::PEOPLE)[0]['query']);
    }

    public function test_a_search_the_api_refuses_is_shown_under_its_box_with_its_status(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersGuardianCreate, PermissionKey::MembersGuardianDelete);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PEOPLE, 403, self::refusal('permissionMissing', 'You may not list people.'));

        $this->get('/admin/people/'.self::OTHER.'/guardians/new?search=adult')->assertForbidden()->assertSee('You may not list people.')->assertSee('Name or email');
    }

    public function test_the_merge_page_shows_both_records_and_asks_whose_sign_in_is_kept(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonMergeWithSignIn);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'Kept One', 'signInAddress' => 'kept@example.org']));
        $this->api->respond('GET', self::PEOPLE.'/'.self::THIRD, 200, self::person(self::THIRD, ['displayName' => 'Merged One']));

        $page = $this->get('/admin/people/'.self::OTHER.'/merges/'.self::THIRD)->assertOk();

        $page->assertSee('Merged One will be merged into Kept One.');
        $page->assertSee('name="keepSignInOfPersonId" value="'.self::OTHER.'"', false)->assertDontSee('value="'.self::THIRD.'" required', false);
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_merge_with_no_sign_in_kept_is_merge_people_and_its_refusal_comes_back_to_the_merge(): void
    {
        $this->holding(PermissionKey::MembersPersonMerge);
        $this->api->respond('POST', self::PEOPLE.'/'.self::OTHER.'/merge', 200, self::person(self::OTHER));
        $this->api->respond('POST', self::PEOPLE.'/'.self::OTHER.'/merge', 422, self::refusal('signInOnRecord', 'One of the records has a sign-in: choose whose is kept.'));

        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD, 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)->assertSessionHas('admin.done', 'Records merged');
        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD, 'etag' => self::PERSON_TAG])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/merges/'.self::THIRD);

        $this->assertSame(['mergedPersonId' => self::THIRD], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/merge')[0]['body']);
    }

    public function test_a_merge_that_keeps_a_sign_in_is_merge_people_with_sign_in(): void
    {
        $this->holding(PermissionKey::MembersPersonMergeWithSignIn);
        $this->api->respond('POST', self::PEOPLE.'/'.self::OTHER.'/mergeWithSignIn', 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD, 'etag' => self::PERSON_TAG])
            ->assertSessionHas('admin.done', 'Records merged');

        $this->assertSame(['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/mergeWithSignIn')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', self::PEOPLE.'/'.self::OTHER.'/merge'));
    }

    public function test_a_merge_that_keeps_a_sign_in_asks_a_reauthentication_for_the_kept_record_and_sends_both_ids_again(): void
    {
        $this->holding(PermissionKey::MembersPersonMergeWithSignIn);
        $merges = self::PEOPLE.'/'.self::OTHER.'/mergeWithSignIn';
        $this->api->respond('POST', $merges, 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 201, ['id' => 'ZqZqZq01', 'etag' => '"rd79695bc44c69469de4dc7163338d8d2"', 'action' => 'Merge two records.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->respond('POST', '/api/v1/frontendReauthentications/ZqZqZq01/answers', 204);
        $this->api->respond('POST', $merges, 200, self::person(self::OTHER));

        $this->post('/admin/people/'.self::OTHER.'/merges', ['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD, 'etag' => self::PERSON_TAG])
            ->assertRedirect();
        $asked = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($asked);
        $this->assertSame('mergePeopleWithSignIn', $asked['operationId']);
        $this->assertSame(['personId' => self::OTHER], $asked['pathParameters']);
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state);
        $this->post('/admin/people/'.self::OTHER.'/merges', [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER)->assertSessionHas('admin.done', 'Records merged');

        $sent = $this->api->callsTo('POST', $merges);
        $this->assertCount(2, $sent);
        $this->assertSame(['mergedPersonId' => self::THIRD, 'keepSignInOfPersonId' => self::THIRD], $sent[1]['body']);
    }

    public function test_save_redraws_the_form_and_the_head_in_place(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonEdit, PermissionKey::MembersPersonEdit);
        $path = self::PEOPLE.'/'.self::OTHER;
        $page = '/admin/people/'.self::OTHER;
        $this->api->respond('GET', $path, 200, self::person(self::OTHER));
        $this->api->respond('PATCH', $path, 200, self::person(self::OTHER, ['displayName' => 'Sam', 'phone' => '+15555550123']));
        $this->api->respond('GET', $path, 200, self::person(self::OTHER, ['displayName' => 'Sam', 'phone' => '+15555550123']));
        $address = ['lines' => ['', ''], 'city' => '', 'region' => '', 'postalCode' => '', 'country' => ''];
        $contact = ['name' => '', 'phone' => '', 'relationship' => ''];
        $drawn = ['displayName' => 'Sample Person', 'email' => 'sample@example.org', 'phone' => '+15555550100', 'postalAddress' => $address, 'emergencyContact' => $contact];

        $opener = InPlace::part((string) $this->get($page)->assertOk()->getContent(), 'personDetails');
        $this->call('PATCH', $page, [...$drawn, 'displayName' => 'Sam', 'phone' => '+15555550123', 'drawn' => $drawn, 'etag' => self::PERSON_TAG], [], [], InPlace::pressed(ShowPerson::DETAILS, 'http://localhost'.$page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.$page);
        $html = (string) $this->get($page, InPlace::read(ShowPerson::DETAILS))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowPerson::DETAILS);

        $this->assertStringContainsString('data-mh-target="'.ShowPerson::DETAILS.'" data-testid="personForm"', $opener);
        $this->assertStringContainsString('+15555550123', $parts['personDetails']);
        $this->assertStringContainsString('<h1 class="page-title">Sam</h1>', $parts['personHead']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Person saved</div>', $html);
    }

    public function test_a_guardian_is_removed_in_place_and_added_from_the_search_whose_refusal_is_drawn_in_the_results(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersGuardianCreate, PermissionKey::MembersGuardianDelete);
        $path = self::PEOPLE.'/'.self::OTHER;
        $page = '/admin/people/'.self::OTHER;
        $find = $page.'/guardians/new';
        $this->api->respond('DELETE', $path.'/guardians/'.self::THIRD, 204);
        $this->api->respond('GET', $path, 200, self::person(self::OTHER, ['guardians' => []]));
        $this->api->respond('POST', $path.'/guardians', 422, self::refusal('guardianNotAdult', 'A guardian is an adult on record.'));
        $this->api->respond('GET', $path, 200, self::person(self::OTHER));
        $this->api->respond('GET', self::PEOPLE, 200, self::page([self::person(self::ME, ['displayName' => 'Found Adult'])]));
        $this->api->respond('POST', $path.'/guardians', 201, ['id' => self::ME, 'etag' => '"r3d272cd999f2a4b7e108d67ca07e6228"', 'name' => 'Found Adult']);

        $this->call('POST', $page.'/guardians/'.self::THIRD.'/removal', [], [], [], InPlace::pressed(ShowPerson::GUARDIANS, 'http://localhost'.$page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.$page);
        $html = (string) $this->get($page, InPlace::read(ShowPerson::GUARDIANS))->assertOk()->getContent();
        $guardians = InPlace::part($html, 'personGuardians');
        $this->call('POST', $page.'/guardians', ['guardianPersonId' => self::ME, 'search' => 'found'], [], [], InPlace::pressed('findResults', 'http://localhost'.$find.'?search=found'))
            ->assertRedirect('http://localhost'.$find.'?search=found');
        $found = InPlace::part((string) $this->get($find.'?search=found', InPlace::read('findResults'))->assertOk()->getContent(), 'findResults');
        $this->call('POST', $page.'/guardians', ['guardianPersonId' => self::ME, 'search' => 'found'], [], [], InPlace::pressed('findResults', 'http://localhost'.$find.'?search=found'))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost'.$page);

        $this->assertStringContainsString('data-testid="noGuardians"', $guardians);
        $this->assertStringNotContainsString('data-testid="done"', $html);
        $this->assertStringContainsString('A guardian is an adult on record.', $found, 'A refused Add is drawn in the results, beside the press.');
        $this->assertStringContainsString('data-mh-target="findResults"', $found);
        $this->assertCount(1, $this->api->callsTo('DELETE', $path.'/guardians/'.self::THIRD), 'The guardian is removed once.');
    }

    public function test_the_guardians_redrawn_for_an_admin_who_may_not_manage_guardians_draw_remove_disabled(): void
    {
        $this->holding(PermissionKey::MembersPersonView, PermissionKey::MembersPersonPhotoView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->respond('GET', self::PEOPLE.'/'.self::OTHER, 200, self::person(self::OTHER, ['guardians' => [['id' => self::THIRD, 'etag' => '"rf79ca34e1874e6846b02670dff991fb9"', 'name' => 'Grown Up', 'email' => null, 'phone' => null]]]));

        $html = (string) $this->get('/admin/people/'.self::OTHER, InPlace::read(ShowPerson::GUARDIANS))->assertOk()->getContent();

        InPlace::assertDisabledIn(InPlace::part($html, 'personGuardians'), 'removeGuardian');
    }
}
