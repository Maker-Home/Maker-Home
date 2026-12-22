<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson;
use App\Http\Middleware\RespondToModal;
use App\Services\Admin\AdminFeedback;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\ProgramAnswers;
use Tests\Support\RequirementAnswers as R;

/**
 * A person's onboarding opened from a program (docs/design.md MEM-22, MEM-13, EVT-1): the person read with
 * the program, and one step for each field the program lists, in its order, each with Confirm and Edit that
 * set it through the program where the read names it among the fields the caller may set, and Use this
 * photo; a field the read gives and the caller may not set drawn with its buttons disabled; one it
 * neither gives nor names left out, never drawn as not on record; and Grant, which grants what the program
 * grants and goes back to where the page was opened from with its line.
 */
final class OnboardingProgramStepsTest extends PortalTestCase
{
    /** The person onboarded. */
    private const string NEW_MEMBER = 'new3928c';

    /** Their record on the API. */
    private const string PERSON = '/api/v1/people/'.self::NEW_MEMBER;

    /** Their page, opened from the program. */
    private const string PAGE = '/portal/onboarding/'.self::NEW_MEMBER.'?program=orida163';

    /** What a guide holds by their instructor certification, within the program. */
    private const array GUIDE = ['members.identityCheck.view', 'members.identityCheck.create', 'members.programField.edit', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create'];

    /** Every field the program lists, as the read names them among those the caller may set. */
    private const array SETTABLE = [['field' => 'privatePhoto'], ['field' => 'dateOfBirth'], ['field' => 'emergencyContact'], ['field' => 'profileField', 'profileFieldKey' => 'skills']];

    /** A picture's bytes. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsample";

    /** Now: noon of today. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
    }

    /**
     * The program: it lists the private photo, the date of birth, the emergency contact and the
     * organization's field Skills, and grants the orientation.
     *
     * @return array<string, mixed>
     */
    private static function program(): array
    {
        return ProgramAnswers::program('orientation', [
            'etag' => '"r5da48533e65dced45d9d38cdd8cf5344"',
            'name' => 'New member orientation', 'rosterType' => 'onboarding', 'rosterScope' => 'notCompleted',
            'instructorEditableFields' => [['field' => 'privatePhoto'], ['field' => 'dateOfBirth'], ['field' => 'emergencyContact'], ['field' => 'profileField', 'profileFieldKey' => 'skills']],
            'grantedCertifications' => [['id' => A::id('orientationCert'), 'etag' => '"r1c8c46f3f6c11cec9de62690e0f5857b"', 'name' => 'Orientation']],
        ]);
    }

    /**
     * The person as their instructor reads them with the program: their ID checks and their holdings, no
     * agreements, the listed fields, a photo they gave, and which of the program's fields the caller may set.
     *
     * @param  list<array<string, mixed>>  $holdings  Their holdings.
     * @param  list<array<string, string>>  $settable  The program's fields the caller may set.
     * @return array<string, mixed>
     */
    private static function student(array $holdings = [], array $settable = self::SETTABLE): array
    {
        return self::personResponse(self::NEW_MEMBER, [
            'displayName' => 'Sam', 'privatePhoto' => null, 'photoUrl' => ContractAnswers::PHOTO_URL, 'status' => 'good',
            'dateOfBirth' => '2001-04-02',
            'emergencyContact' => ['name' => 'Alex Sample', 'phone' => '+15555550100', 'relationship' => 'Parent'],
            'profileFields' => [['fieldKey' => 'skills', 'name' => 'Skills', 'type' => 'text', 'value' => 'Welding']],
            'included' => ['identityChecks' => A::list([]), 'certificationHoldings' => A::list($holdings)],
            'includable' => ['identityChecks', 'certificationHoldings'],
            'includeWaiting' => [],
            'programFields' => ['program' => A::id('orientation'), 'settable' => $settable],
        ]);
    }

    /**
     * Sign in and script the page's reads.
     *
     * @param  list<string>  $permissions  What the signed-in person holds.
     * @param  list<array<string, string>>  $settable  The program's fields the read names as ones the caller may set.
     */
    private function scriptPage(array $permissions = self::GUIDE, array $settable = self::SETTABLE): void
    {
        $this->signInAsMember(permissions: $permissions);
        $this->api->fallback('GET', self::PERSON, 200, self::student([], $settable));
        $this->api->fallback('GET', self::PERSON.'/requirements', 200, R::list(self::NEW_MEMBER, [R::identityCheck(false)]));
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('orientation'), 200, self::program());
        $this->api->respondWithFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');
    }

    public function test_opened_from_a_program_each_field_it_lists_is_a_step_in_its_order_and_a_step_not_read_is_left_out(): void
    {
        $this->scriptPage();

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringNotContainsString('data-testid="stepAgreement"', $steps, 'The program\'s certification requires no agreement.');
        $this->assertStringContainsString('data-testid="onboardingCount">3 of 6 done</p>', $steps);
        $this->assertMatchesRegularExpression('#data-testid="stepIdentity".*data-testid="stepPhoto".*id="stepDateOfBirth".*id="stepEmergencyContact".*id="stepProfileFieldskills".*id="stepGrant"#s', $steps);
        $this->assertStringContainsString('data-testid="stepDateOfBirthLine">April 2, 2001</span>', $steps);
        $this->assertStringContainsString('data-testid="stepEmergencyContactLine">Alex Sample, +15555550100, Parent</span>', $steps);
        $this->assertStringContainsString('<span class="mh-onboarding__name">Skills</span>', $steps);
        $this->assertStringContainsString('data-testid="stepOrientationLine">Not granted yet: Orientation.</span>', $steps);
        $this->assertStringContainsString('<span class="mh-onboarding__name">New member orientation</span>', $steps);
        $this->assertStringContainsString('href="http://localhost/portal/onboarding/'.self::NEW_MEMBER.'/program-fields/dateOfBirth/edit?program='.A::id('orientation').'" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::STEPS.'" data-testid="stepDateOfBirthEdit">Edit</a>', $steps);
        $this->assertStringContainsString('data-testid="stepPhotoUse"', $steps);
        $this->assertSame(A::id('orientation'), $this->api->callsTo('GET', self::PERSON)[0]['query']['program'] ?? null, 'The person is read with the program.');
        $this->assertSame(['certificationId' => A::id('orientationCert')], $this->api->callsTo('GET', self::PERSON.'/requirements')[0]['query'], 'What the program grants is what is asked of.');
    }

    public function test_a_program_that_cannot_be_read_draws_its_refusal_in_place_of_the_fields_and_grant(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->fallback('GET', self::PERSON, 200, self::student());
        $this->api->fallback('GET', self::PERSON.'/requirements', 200, R::list(self::NEW_MEMBER, [R::identityCheck(false)]));
        $this->api->respond('GET', '/api/v1/programs/'.A::id('orientation'), 429, A::refusal('overLimit', 'Too many requests. Try again in a minute.'));
        $this->api->respondWithFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $steps = InPlace::part($html, ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="stepRefused"', $steps, 'The step stands where the program\'s fields would be.');
        $this->assertStringNotContainsString('Too many requests. Try again in a minute.', $steps, 'A refusal for the rate limit says nothing of its own in the step.');
        $this->assertSame(1, substr_count($html, 'data-testid="overLimit"'), 'The page says once at the top how long to wait.');
        $this->assertStringContainsString('Too many requests. Wait 60 seconds and reload.', $html);
        $this->assertStringNotContainsString('data-testid="stepPhoto"', $steps, 'No field step of no program is drawn.');
        $this->assertStringNotContainsString('id="stepDateOfBirth"', $steps);
        $this->assertStringNotContainsString('id="stepGrant"', $steps);
        $this->assertStringNotContainsString('data-testid="stepIdentity"', $steps, 'What is required is not known without the program, so nothing of it is drawn.');
        $this->assertStringContainsString('data-testid="onboardingCount">0 of 0 done</p>', $steps, 'The refusal is not counted.');
    }

    public function test_the_organizations_fields_refused_draw_their_refusal_where_their_steps_would_be(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->fallback('GET', self::PERSON, 200, ['etag' => '"r32012bee2fbd53330a5a522695b3ca9d"', ...self::student(), 'profileFields' => []]);
        $this->api->fallback('GET', self::PERSON.'/requirements', 200, R::list(self::NEW_MEMBER, [R::identityCheck(false)]));
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('orientation'), 200, self::program());
        $this->api->respondWithFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');
        $this->api->respond('GET', '/api/v1/profileFields', 429, A::refusal('overLimit', 'Too many requests. Try again in a minute.'));

        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $steps = InPlace::part($html, ShowOnboardingPerson::STEPS);

        $this->assertMatchesRegularExpression('#id="stepEmergencyContact".*data-testid="stepRefused">.*id="stepGrant"#s', $steps, 'The step stands where the fields would be.');
        $this->assertStringNotContainsString('Too many requests. Try again in a minute.', $steps, 'A refusal for the rate limit says nothing of its own in the step.');
        $this->assertSame(1, substr_count($html, 'data-testid="overLimit"'), 'The page says once at the top how long to wait.');
        $this->assertStringNotContainsString('id="stepProfileFieldskills"', $steps);
    }

    public function test_a_date_of_birth_not_on_record_is_left_out_for_a_caller_who_may_not_set_it(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->fallback('GET', self::PERSON, 200, ['etag' => '"r32012bee2fbd53330a5a522695b3ca9d"', ...self::student([], [['field' => 'emergencyContact']]), 'dateOfBirth' => null]);
        $this->api->fallback('GET', self::PERSON.'/requirements', 200, R::list(self::NEW_MEMBER, [R::identityCheck(false)]));
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('orientation'), 200, self::program());
        $this->api->respondWithFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringNotContainsString('id="stepDateOfBirth"', $steps);
        $this->assertStringContainsString('id="stepEmergencyContact"', $steps, 'A field on record is still drawn.');
    }

    public function test_confirm_sends_the_value_on_record_through_the_program_and_redraws_the_steps_in_place(): void
    {
        $this->scriptPage();
        $this->api->respond('PATCH', self::PERSON.'/programFields', 200, self::student());
        $this->api->respond('PATCH', self::PERSON.'/programFields', 200, self::student());
        $this->api->respond('PATCH', self::PERSON.'/programFields', 200, self::student());
        $page = 'http://localhost'.self::PAGE;

        $this->call('PATCH', '/portal/onboarding/'.self::NEW_MEMBER.'/program-fields?program='.A::id('orientation'), ['etag' => self::MEMBER_TAG, 'field' => 'dateOfBirth', 'confirmed' => '1', 'dateOfBirth' => '2001-04-02'], [], [], InPlace::pressed(ShowOnboardingPerson::STEPS, $page))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, $page);
        $this->patch('/portal/onboarding/'.self::NEW_MEMBER.'/program-fields?program='.A::id('orientation'), ['etag' => self::MEMBER_TAG, 'field' => 'emergencyContact', 'confirmed' => '1', 'emergencyContact' => ['name' => 'Alex Sample', 'phone' => '+15555550100', 'relationship' => 'Parent']]);
        $this->patch('/portal/onboarding/'.self::NEW_MEMBER.'/program-fields?program='.A::id('orientation'), ['etag' => self::MEMBER_TAG, 'field' => 'profileField:skills', 'confirmed' => '1', 'value' => ['type' => 'text', 'value' => 'Welding']]);

        $this->assertSame([
            ['program' => A::id('orientation'), 'dateOfBirth' => '2001-04-02'],
            ['program' => A::id('orientation'), 'emergencyContact' => ['name' => 'Alex Sample', 'phone' => '+15555550100', 'relationship' => 'Parent']],
            ['program' => A::id('orientation'), 'profileFields' => [['fieldKey' => 'skills', 'value' => 'Welding']]],
        ], array_column($this->api->callsTo('PATCH', self::PERSON.'/programFields'), 'body'));
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::STEPS))->assertOk()->getContent();
        $this->assertStringContainsString('id="stepDateOfBirth"', InPlace::part($html, ShowOnboardingPerson::STEPS), 'The steps are redrawn for the program.');
        $this->assertMatchesRegularExpression('#data-testid="stepDateOfBirthConfirm"[^>]*>\s*<input type="hidden" name="_token"[^>]*>\s*<input type="hidden" name="_method" value="PATCH">\s*<input type="hidden" name="etag" value="'.preg_quote(e(self::MEMBER_TAG), '#').'">#',
            InPlace::part($html, ShowOnboardingPerson::STEPS), 'Confirm carries the tag of the person as the steps read them.');
        $this->assertSame(self::MEMBER_TAG, $this->api->callsTo('PATCH', self::PERSON.'/programFields')[0]['headers']['If-Match'] ?? null);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Field confirmed</div>', $html);
    }

    public function test_edit_opens_the_profiles_own_inputs_and_its_save_sets_the_field_and_a_refusal_comes_back_to_the_form(): void
    {
        $this->scriptPage();
        $form = $this->get('/portal/onboarding/'.self::NEW_MEMBER.'/program-fields/emergencyContact/edit?program='.A::id('orientation'))->assertOk();
        $form->assertSee('name="emergencyContact[name]"', false)->assertSee('value="Alex Sample"', false)
            ->assertSee('action="http://localhost/portal/onboarding/'.self::NEW_MEMBER.'/program-fields?program='.A::id('orientation').'"', false);

        $this->api->respond('PATCH', self::PERSON.'/programFields', 200, self::student());
        $this->api->respond('PATCH', self::PERSON.'/programFields', 422, A::refusal('inChargeElsewhere', 'You can\'t change the date of birth while the import keeps it.', ['dateOfBirth' => 'The import keeps it.']));
        $this->patch('/portal/onboarding/'.self::NEW_MEMBER.'/program-fields?program='.A::id('orientation'), ['etag' => self::MEMBER_TAG, 'field' => 'emergencyContact', 'emergencyContact' => ['name' => 'Riley Sample', 'phone' => '+15555550111', 'relationship' => '']])
            ->assertRedirect('http://localhost'.self::PAGE);
        $edit = '/portal/onboarding/'.self::NEW_MEMBER.'/program-fields/dateOfBirth/edit?program='.A::id('orientation');
        $this->from($edit)->patch('/portal/onboarding/'.self::NEW_MEMBER.'/program-fields?program='.A::id('orientation'), ['etag' => self::MEMBER_TAG, 'field' => 'dateOfBirth', 'dateOfBirth' => '2099-01-01'])
            ->assertRedirect('http://localhost'.$edit);

        $this->assertSame(['program' => A::id('orientation'), 'emergencyContact' => ['name' => 'Riley Sample', 'phone' => '+15555550111']], $this->api->callsTo('PATCH', self::PERSON.'/programFields')[0]['body']);
        $this->get($edit)->assertOk()->assertSee('The import keeps it.');
    }

    public function test_a_field_of_the_organizations_is_shown_confirmed_and_edited_by_its_type(): void
    {
        $this->scriptPage();
        $student = ['profileFields' => [['fieldKey' => 'skills', 'name' => 'Skills', 'type' => 'multipleChoice', 'value' => ['Welding', 'Lathe']]]] + self::student();
        $this->api->respond('GET', self::PERSON, 200, $student);
        $this->api->respond('GET', self::PERSON, 200, $student);
        $this->api->respond('GET', '/api/v1/profileFields', 200, A::list([['key' => 'skills', 'etag' => '"r4d7533d3649fbad0b8bd13d119433cab"', 'name' => 'Skills', 'type' => 'multipleChoice', 'choices' => ['Welding', 'Sewing'], 'visibility' => 'profile', 'inWebsiteDirectory' => false, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT]]));
        $this->api->respond('PATCH', self::PERSON.'/programFields', 200, self::student());
        $this->api->respond('PATCH', self::PERSON.'/programFields', 200, self::student());
        $this->api->respond('PATCH', self::PERSON.'/programFields', 400, A::refusal('invalidArgument', 'Some of what you entered is not right.', ['profileFields.0.value' => 'Choose only from the choices offered.']));
        $set = '/portal/onboarding/'.self::NEW_MEMBER.'/program-fields?program='.A::id('orientation');
        $edit = '/portal/onboarding/'.self::NEW_MEMBER.'/program-fields/profileField:skills/edit?program='.A::id('orientation');

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        $form = (string) $this->get($edit)->assertOk()->getContent();
        $this->patch($set, ['etag' => self::MEMBER_TAG, 'field' => 'profileField:skills', 'confirmed' => '1', 'value' => ['type' => 'multipleChoice', 'value' => ['Welding', 'Lathe']]]);
        $this->patch($set, ['etag' => self::MEMBER_TAG, 'field' => 'profileField:skills', 'value' => ['type' => 'multipleChoice', 'value' => ['Sewing']]]);
        $this->from($edit)->patch($set, ['etag' => self::MEMBER_TAG, 'field' => 'profileField:skills', 'value' => ['type' => 'multipleChoice', 'value' => ['Wood']]])->assertRedirect('http://localhost'.$edit);

        $this->assertStringContainsString('data-testid="stepProfileFieldskillsLine">Welding, Lathe</span>', $steps);
        $this->assertStringContainsString('<input type="hidden" name="value[type]" value="multipleChoice">', $steps);
        $this->assertStringContainsString('<input type="hidden" name="value[value][1]" value="Lathe">', $steps);
        $this->assertMatchesRegularExpression('#name="value\[value\]\[\]" value="Welding"\s*checked#', $form);
        $this->assertMatchesRegularExpression('#name="value\[value\]\[\]" value="Sewing"\s*>#', $form);
        $this->assertStringContainsString('Lathe (no longer offered)', $form);
        $this->assertSame([
            ['program' => A::id('orientation'), 'profileFields' => [['fieldKey' => 'skills', 'value' => ['Welding', 'Lathe']]]],
            ['program' => A::id('orientation'), 'profileFields' => [['fieldKey' => 'skills', 'value' => ['Sewing']]]],
            ['program' => A::id('orientation'), 'profileFields' => [['fieldKey' => 'skills', 'value' => ['Wood']]]],
        ], array_column($this->api->callsTo('PATCH', self::PERSON.'/programFields'), 'body'));
        $this->api->respond('GET', self::PERSON, 200, $student);
        $this->api->respond('GET', '/api/v1/profileFields', 200, A::list([['key' => 'skills', 'etag' => '"r4d7533d3649fbad0b8bd13d119433cab"', 'name' => 'Skills', 'type' => 'multipleChoice', 'choices' => ['Welding', 'Sewing'], 'visibility' => 'profile', 'inWebsiteDirectory' => false, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT]]));
        $again = (string) $this->get($edit)->assertOk()->getContent();
        $this->assertStringContainsString('<div class="invalid-feedback d-block" id="onboardingProgramField-profileFields-0-value-error">Choose only from the choices offered.</div>', $again);
        $this->assertMatchesRegularExpression('#value="Wood"\s*checked[^>]*>\s*<span class="form-check-label">Wood \(no longer offered\)</span>#', $again, 'What was sent comes back ticked.');
    }

    public function test_use_this_photo_keeps_the_photo_they_gave_as_their_private_photo(): void
    {
        $this->scriptPage();
        $this->api->respond('PUT', self::PERSON.'/privatePhoto', 200, self::student());

        $this->post('/portal/onboarding/'.self::NEW_MEMBER.'/private-photo/from-photo?program='.A::id('orientation'), ['etag' => self::MEMBER_TAG])->assertRedirect('http://localhost'.self::PAGE);

        $this->assertSame(self::PICTURE, $this->api->callsTo('PUT', self::PERSON.'/privatePhoto')[0]['body']);
    }

    public function test_a_field_the_caller_may_see_and_not_set_is_drawn_disabled_with_the_kits_sentence(): void
    {
        $this->scriptPage(self::GUIDE, []);

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'stepDateOfBirthConfirm');
        self::assertControlDisabled($page, 'stepDateOfBirthEdit');
        self::assertControlDisabled($page, 'stepEmergencyContactEdit');
        $this->assertStringContainsString('data-testid="stepDateOfBirthLine">April 2, 2001</span>', InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS), 'The value is shown.');
    }

    public function test_an_instructor_of_another_program_is_drawn_no_step_for_a_field_they_neither_see_nor_set(): void
    {
        $this->signInAsMember(permissions: self::GUIDE);
        $this->api->fallback('GET', self::PERSON, 200, ['etag' => '"r32012bee2fbd53330a5a522695b3ca9d"', ...array_diff_key(self::student([], []), ['dateOfBirth' => true, 'emergencyContact' => true, 'profileFields' => true])]);
        $this->api->fallback('GET', self::PERSON.'/requirements', 200, R::list(self::NEW_MEMBER, [R::identityCheck(false)]));
        $this->api->fallback('GET', '/api/v1/programs/'.A::id('orientation'), 200, self::program());
        $this->api->respondWithFile('GET', self::PERSON.'/photo', self::PICTURE, 'image/png', 'photo.png');

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        foreach (['data-testid="stepPhoto"', 'id="stepDateOfBirth"', 'id="stepEmergencyContact"', 'id="stepProfileFieldskills"', 'Not on record.'] as $absent) {
            $this->assertStringNotContainsString($absent, $steps, 'A field the read neither gives nor names is left out.');
        }
        $this->assertStringContainsString('id="stepGrant"', $steps);
    }

    public function test_use_this_photo_is_offered_only_where_the_read_names_the_private_photo(): void
    {
        $this->scriptPage(self::GUIDE, [['field' => 'dateOfBirth']]);
        $this->api->fallback('GET', self::PERSON, 200, ['etag' => '"r32012bee2fbd53330a5a522695b3ca9d"', ...self::student([], [['field' => 'dateOfBirth']]), 'privatePhoto' => ['url' => 'https://server.example.org/api/v1/people/Ph0to001/privatePhoto?v=0123456789abcdef', 'takenAt' => $this->now->format(C::MOMENT), 'takenBy' => null]]);
        $this->api->fallback('GET', self::PERSON.'/requirements', 200, R::list(self::NEW_MEMBER, [R::identityCheck(false)]));
        $this->api->respondWithFile('GET', self::PERSON.'/privatePhoto', self::PICTURE, 'image/png', 'private.png');

        $page = $this->get(self::PAGE)->assertOk();
        $steps = InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="stepPhoto"', $steps, 'A photo on record is shown.');
        $this->assertStringNotContainsString('data-testid="stepPhotoUse"', $steps);
        self::assertControlDisabled($page, 'stepPhotoAction');
    }

    public function test_grant_from_a_program_grants_what_it_grants_and_goes_back_to_the_class_with_its_line(): void
    {
        $this->scriptPage();
        $this->api->respond('POST', self::PERSON.'/certificationHoldings', 200, $this->holding());
        $from = '?program='.A::id('orientation').'&class='.A::id('tourClass');

        $this->get('/portal/onboarding/'.self::NEW_MEMBER.'/grant'.$from)->assertOk()
            ->assertSee('This grants Orientation.')->assertSee('name="certificationIds[]" value="'.A::id('orientationCert').'"', false);
        $this->call('POST', '/portal/onboarding/'.self::NEW_MEMBER.'/grant'.$from, ['certificationIds' => [A::id('orientationCert'), A::id('other')], 'note' => 'Onboarded after the tour.', 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(RespondToModal::GO_HEADER, 'http://localhost/portal/teaching/'.A::id('tourClass'));

        $calls = $this->api->callsTo('POST', self::PERSON.'/certificationHoldings');
        $this->assertCount(1, $calls, 'Only what the program grants is granted.');
        $this->assertSame(A::id('orientationCert'), $calls[0]['body']['certificationId'] ?? null);
        $this->assertSame('Certifications granted', session(AdminFeedback::DONE), 'The class\'s page says what was granted.');
    }

    /**
     * The person's holding of the orientation, granted now.
     *
     * @return array<string, mixed>
     */
    private function holding(): array
    {
        $at = $this->now->format(C::MOMENT);

        return ['id' => A::id('holding'), 'etag' => '"r0947cbf9e3a2d272d30b24cd041ef5a2"', 'person' => ['id' => self::NEW_MEMBER, 'etag' => '"r2f481a6e0fa0957f4683f460ed7272f8"', 'name' => 'Sam'], 'certification' => ['id' => A::id('orientationCert'), 'etag' => '"rcebc1f09cdc56a2d58733caa8d4de3ce"', 'name' => 'Orientation'],
            'state' => 'current', 'validFrom' => $this->now->format('Y-m-d'), 'validUntil' => null, 'renewableFrom' => null, 'renewableUntil' => null,
            'documents' => [], 'area' => null, 'lastGrant' => ['id' => A::id('grant'), 'etag' => '"ra09402e7616d7b9e2af16ae8784af45a"', 'method' => 'hand', 'grantedBy' => ['id' => A::id('admin'), 'etag' => '"r82bb1f9698893c637a0e7dabbf3e1baf"', 'name' => 'Sample Admin'], 'note' => null, 'grantedAt' => $at, 'periodStartsOn' => $this->now->format('Y-m-d'), 'sourceSession' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'neededBy' => [], 'createdAt' => $at, 'updatedAt' => $at];
    }
}
