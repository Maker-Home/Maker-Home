<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Onboarding\ShowGrant;
use App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson;
use App\Http\Middleware\AnswerModal;
use App\Support\Kit\NoPermission;
use App\Support\Portal\OnboardingWords;
use Carbon\CarbonImmutable;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\RequirementAnswers as R;

/**
 * The last step of a person's onboarding, Grant (docs/design.md MEM-22, CERT-15, ACC-30, SEC-59), with the client
 * faked: Grant drawn disabled, naming what is still needed, for a person who meets none of what is required and for
 * one who meets some, and opening the confirm once every requirement is met, whatever the caller may read of the
 * records behind them; a requirement two certifications share drawn and named once; Grant drawn disabled without
 * the permission to grant, the steps still drawn;
 * the confirm naming only what entering requires and the person does not hold, with Note filled in; the
 * grants, one call for each with a key of its own, from the modal; a refusal after one went through; a
 * refusal for requirements not met, in the server's words; and a reauthentication asked before anything is
 * granted.
 */
final class OnboardingGrantTest extends PortalTestCase
{
    /** The person onboarded. */
    private const string NEW_MEMBER = 'newMemberxxxxxxxxxxxxx';

    /** Their page. */
    private const string PAGE = '/portal/onboarding/'.self::NEW_MEMBER;

    /** Their record on the API. */
    private const string PERSON = '/api/v1/people/'.self::NEW_MEMBER;

    /** Where a grant is sent. */
    private const string GRANTS = self::PERSON.'/certificationHoldings';

    /** What a person who onboards holds. */
    private const array ONBOARDS = ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.agreementSignature.view', 'members.agreementSignature.edit', 'members.paperSignature.create', 'members.signatureRequest.create', 'members.signatureRequest.view', 'members.identityCheck.view',
        'members.identityCheck.create', 'members.privatePhoto.edit', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create'];

    /**
     * What the starting role Employee holds of onboarding: it records ID checks and sets the private photo, and
     * neither lists certifications nor grants them.
     */
    private const array STARTING_EMPLOYEE = ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.identityCheck.view', 'members.identityCheck.create', 'members.privatePhoto.edit'];

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
    }

    public function test_grant_waits_naming_what_is_still_needed_until_every_requirement_is_met(): void
    {
        $grant = [];
        foreach ([
            'nothing met' => [R::agreement('releasexxxxxxxxxxxxxxx', 'Liability waiver', false), R::identityCheck(false), R::credential('accessCard', false)],
            'some met' => [R::agreement('releasexxxxxxxxxxxxxxx', 'Liability waiver', true), R::identityCheck(false), R::credential('accessCard', false)],
            'all met' => [R::agreement('releasexxxxxxxxxxxxxxx', 'Liability waiver', true), R::identityCheck(true), R::credential('accessCard', true)],
        ] as $case => $requirements) {
            $this->scriptPage(requirements: $requirements);
            $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
            $this->assertMatchesRegularExpression('#id="stepAgreementreleasexxxxxxxxxxxxxxx".*id="stepIdentity".*id="stepCredential".*id="stepPhoto".*id="stepGrant"#s', $steps, $case.': what is required, in the server\'s order, then the fields, then Grant.');
            $grant[$case] = $steps;
        }

        $this->assertStringContainsString('data-testid="onboardingCount">0 of 5 done</p>', $grant['nothing met']);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled="" title="Still needed: Liability waiver, ID check and Access card." data-testid="stepOrientationAction">Grant<span class="visually-hidden">, Still needed: Liability waiver, ID check and Access card.</span></button>', $grant['nothing met']);
        $this->assertStringContainsString('data-testid="onboardingCount">1 of 5 done</p>', $grant['some met']);
        $this->assertStringContainsString('title="Still needed: ID check and Access card." data-testid="stepOrientationAction">Grant', $grant['some met']);
        $this->assertStringContainsString('data-testid="onboardingCount">3 of 5 done</p>', $grant['all met']);
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'/grant" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::STEPS.'" data-testid="stepOrientationAction">Grant</a>', $grant['all met']);
        $this->assertStringNotContainsString('Still needed', $grant['all met']);
    }

    public function test_a_requirement_two_certifications_share_is_one_step_and_named_once(): void
    {
        $shared = R::agreement('releasexxxxxxxxxxxxxxx', 'Liability waiver', false);
        $this->scriptPage(requirements: [$shared, R::identityCheck(false), ['certification' => ['id' => A::id('tools'), 'etag' => '"rcebc1f09cdc56a2d58733caa8d4de3ce"', 'name' => 'Hand tools']] + $shared], certifications: ['orientation' => 'Orientation', 'tools' => 'Hand tools']);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertSame(['certificationId' => A::id('orientation').','.A::id('tools')], $this->api->callsTo('GET', self::PERSON.'/requirements')[0]['query'], 'Each certification Grant is for is asked of, in one read.');
        $this->assertSame(1, substr_count($steps, 'id="stepAgreementreleasexxxxxxxxxxxxxxx"'), 'The agreement the area above both requires is one step.');
        $this->assertStringContainsString('title="Still needed: Liability waiver and ID check."', $steps);
        $this->assertStringContainsString('data-testid="onboardingCount">0 of 4 done</p>', $steps);
    }

    public function test_a_required_step_is_drawn_as_the_server_says_though_its_record_is_not_given(): void
    {
        $this->scriptPage(requirements: [R::identityCheck(false)], checks: null);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="stepIdentityLine">Not checked yet.</span>', $steps);
        $this->assertStringContainsString('title="Still needed: ID check." data-testid="stepOrientationAction">Grant', $steps);

        $this->scriptPage(requirements: [R::identityCheck(true)], checks: null);
        $done = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        $this->assertStringContainsString('data-testid="stepIdentityLine">ID checked.</span>', $done);
        $this->assertStringContainsString('data-testid="stepOrientationAction">Grant</a>', $done);
    }

    public function test_a_caller_who_may_open_the_tool_and_not_grant_is_drawn_the_steps_and_grant_disabled(): void
    {
        $this->scriptPage(['members.identityCheck.view', 'members.identityCheck.create'], requirements: [R::agreement('releasexxxxxxxxxxxxxxx', 'Liability waiver', false), R::identityCheck(false)]);

        $page = $this->get(self::PAGE)->assertOk();
        $steps = InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('id="stepAgreementreleasexxxxxxxxxxxxxxx"', $steps);
        $this->assertStringContainsString('data-testid="stepIdentityAction">Check ID</a>', $steps);
        self::assertControlDisabled($page, 'stepAgreementAction');
        self::assertControlDisabled($page, 'stepOrientationAction');
    }

    public function test_a_caller_who_may_not_list_certifications_is_drawn_every_required_step_from_the_tools_read(): void
    {
        $this->api->answer('GET', '/api/v1/certifications', 403, A::refusal('permissionMissing', 'You do not have permission to do that.'));
        $this->scriptPage(self::STARTING_EMPLOYEE, requirements: [R::agreement('releasexxxxxxxxxxxxxxx', 'Liability waiver', false), R::identityCheck(false), R::credential('accessCard', false)], keep: true);

        $page = $this->get(self::PAGE)->assertOk();
        $steps = InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/requirements')[0]['query'], 'The tool\'s read names no certification.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/certifications'), 'What the tool grants comes from its read.');
        $this->assertMatchesRegularExpression('#id="stepAgreementreleasexxxxxxxxxxxxxxx".*id="stepIdentity".*id="stepCredentialAccessCard".*id="stepPhoto".*id="stepGrant"#s', $steps);
        $this->assertStringContainsString('data-testid="stepIdentityAction">Check ID</a>', $steps);
        $this->assertStringContainsString('Orientation', $steps);
        self::assertControlDisabled($page, 'stepOrientationAction');
    }

    public function test_grant_is_drawn_disabled_without_the_permission_to_grant_though_every_requirement_is_met(): void
    {
        $this->scriptPage(self::STARTING_EMPLOYEE, requirements: [R::identityCheck(true)]);

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'stepOrientationAction');
        $this->assertStringNotContainsString('Still needed', (string) $page->getContent());
        $this->assertStringNotContainsString('href="http://localhost'.self::PAGE.'/grant"', (string) $page->getContent());
    }

    public function test_a_caller_who_may_grant_names_only_the_certifications_still_to_grant(): void
    {
        $held = [$this->holding('tools', 'Hand tools', 'current')];
        $this->scriptPage(holdings: $held, requirements: [R::identityCheck(false)], certifications: ['orientation' => 'Orientation', 'tools' => 'Hand tools']);

        $this->get(self::PAGE)->assertOk();
        $this->assertSame(['certificationId' => A::id('orientation')], $this->api->callsTo('GET', self::PERSON.'/requirements')[0]['query'], 'A caller who may grant names only what is still to grant.');
    }

    public function test_the_tools_read_draws_nothing_a_certification_the_person_holds_alone_requires(): void
    {
        $tools = ['id' => A::id('tools'), 'etag' => '"rcebc1f09cdc56a2d58733caa8d4de3ce"', 'name' => 'Hand tools'];
        $held = [$this->holding('tools', 'Hand tools', 'current')];
        $this->scriptPage(self::STARTING_EMPLOYEE, holdings: $held, requirements: [R::identityCheck(false), ['certification' => $tools, 'certifications' => [$tools]] + R::credential('accessCard', false)], certifications: ['orientation' => 'Orientation', 'tools' => 'Hand tools']);
        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('id="stepIdentity"', $steps);
        $this->assertStringNotContainsString('stepCredential', $steps, 'The card only Hand tools requires is not asked: the person holds it.');
    }

    public function test_grant_is_drawn_disabled_where_what_is_required_cannot_be_read(): void
    {
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([$this->certification('orientation', 'Orientation')]));
        $this->scriptPage(requirements: [R::identityCheck(true)], refused: true, keep: true);
        $this->api->answer('GET', self::PERSON.'/requirements', 503, A::refusal('unavailable', 'The member system is not answering.'));

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertSame([['certificationId' => A::id('orientation')], []], array_column($this->api->callsTo('GET', self::PERSON.'/requirements'), 'query'), 'The tool\'s read is tried after the named one is refused.');
        $this->assertSame(1, substr_count($steps, 'data-testid="stepRefused"'), 'The named read\'s refusal stands once.');
        $this->assertStringContainsString('The member system is not answering.', $steps);
        $this->assertStringContainsString('<button type="button" class="btn btn-outline-secondary" disabled="" title="'.OnboardingWords::REQUIREMENTS_UNREAD.'" data-testid="stepOrientationAction">Grant', $steps);
    }

    public function test_a_caller_who_grants_within_a_limit_and_acts_in_another_step_is_drawn_the_steps_from_the_tools_read(): void
    {
        foreach ([
            'records ID checks and grants within one area' => ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.identityCheck.view', 'members.identityCheck.create', 'certifications.certificationHolding.create'],
            'sets a course\'s fields and grants through another course' => ['members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.courseField.edit', 'certifications.certificationHolding.create'],
        ] as $who => $permissions) {
            $this->api->forgetAnswers();
            $this->api->answer('GET', '/api/v1/certifications', 200, A::list([$this->certification('orientation', 'Orientation')]));
            $this->api->answer('GET', self::PERSON.'/requirements', 422, A::refusal('unknownReference', 'There is no such certification. Choose one from the list.'));
            $this->scriptPage($permissions, requirements: [R::agreement('releasexxxxxxxxxxxxxxx', 'Liability waiver', false), R::identityCheck(false), R::credential('accessCard', false)], keep: true);

            $page = $this->get(self::PAGE)->assertOk();
            $steps = InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS);

            $this->assertSame([['certificationId' => A::id('orientation')], []], array_slice(array_column($this->api->callsTo('GET', self::PERSON.'/requirements'), 'query'), -2), $who.': the tool\'s read after the named one is refused.');
            $this->assertMatchesRegularExpression('#id="stepAgreementreleasexxxxxxxxxxxxxxx".*id="stepIdentity".*id="stepCredentialAccessCard".*id="stepGrant"#s', $steps, $who);
            $this->assertStringNotContainsString('data-testid="stepRefused"', $steps, $who);
            $this->assertStringContainsString('title="Still needed: Liability waiver, ID check and Access card." data-testid="stepOrientationAction">Grant', $steps, $who);
        }
    }

    public function test_a_step_whose_state_the_caller_is_not_shown_has_no_mark_and_its_acts_are_disabled(): void
    {
        $this->scriptPage(self::STARTING_EMPLOYEE, requirements: [R::agreement('releasexxxxxxxxxxxxxxx', 'Liability waiver', null), R::identityCheck(false), R::credential('either', null)]);

        $page = $this->get(self::PAGE)->assertOk();
        $steps = InPlace::part((string) $page->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringNotContainsString('data-testid="stepAgreementMark"', $steps);
        $this->assertStringNotContainsString('data-testid="stepCredentialMark"', $steps);
        $this->assertStringContainsString('data-testid="stepIdentityMark"', $steps);
        $this->assertSame(2, substr_count($steps, '>'.NoPermission::WORDS.'</span>'), 'Each says the caller does not have permission.');
        self::assertControlDisabled($page, 'stepAgreementAction');
        self::assertControlDisabled($page, 'stepCredentialCard');
        self::assertControlDisabled($page, 'scanPanelButton');
        $this->assertStringContainsString('data-testid="onboardingCount">0 of 3 done</p>', $steps, 'Neither is counted.');
    }

    public function test_the_confirm_names_what_entering_requires_and_is_not_held_in_the_lists_order_with_note_filled_in(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 200, $this->newMember([$this->holding('safety', 'Shop safety', 'current'), $this->holding('tools', 'Hand tools', 'expired')]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([$this->certification('orientation', 'Orientation'), $this->certification('safety', 'Shop safety'), $this->certification('tools', 'Hand tools')]));

        $form = $this->get(self::PAGE.'/grant');

        self::assertPortalPage($form);
        $form->assertSeeInOrder(['Grant', 'This grants Orientation and Hand tools.', 'name="certificationIds[]" value="'.A::id('orientation').'"', 'name="certificationIds[]" value="'.A::id('tools').'"',
            'Note', ShowGrant::NOTE, 'You can&#039;t undo this here. An admin can revoke it.', 'Cancel', 'Grant'], false)
            ->assertDontSee('value="'.A::id('safety').'"', false);
        $this->assertSame(['include' => 'certificationHoldings'], $this->api->callsTo('GET', self::PERSON)[0]['query']);
    }

    public function test_grant_sends_one_call_for_each_with_a_key_of_its_own_and_the_steps_say_so(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $key = str_repeat('a', 32);
        $this->scriptReads([]);
        $this->api->answer('POST', self::GRANTS, 200, $this->holding('orientation', 'Orientation', 'current'));
        $this->api->answer('POST', self::GRANTS, 200, $this->holding('tools', 'Hand tools', 'current'));

        $this->call('POST', self::PAGE.'/grant', ['certificationIds' => [A::id('orientation'), A::id('tools')], 'note' => 'Toured with the shop lead.', 'idempotencyKey' => $key], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/portal/onboarding');

        $calls = $this->api->callsTo('POST', self::GRANTS);
        $this->assertCount(2, $calls);
        $this->assertSame(['certificationId' => A::id('orientation'), 'note' => 'Toured with the shop lead.'], $calls[0]['body']);
        $this->assertSame($key.'.'.A::id('orientation'), $calls[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(['certificationId' => A::id('tools'), 'note' => 'Toured with the shop lead.'], $calls[1]['body']);
        $this->assertSame($key.'.'.A::id('tools'), $calls[1]['headers']['Idempotency-Key'] ?? null);
        $this->api->fallback('GET', '/api/v1/people', 200, A::list([]));
        $html = (string) $this->get('/portal/onboarding')->assertOk()->getContent();
        $this->assertStringContainsString('data-mh-notice data-testid="done">Sam is granted Orientation and Hand tools.</div>', $html, 'The grant goes back to the tool\'s first page with its line.');
    }

    public function test_a_refusal_after_one_went_through_says_so_and_the_confirm_names_only_what_is_still_not_held(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptReads([]);
        $this->api->answer('POST', self::GRANTS, 200, $this->holding('orientation', 'Orientation', 'current'));
        $this->api->answer('POST', self::GRANTS, 409, A::refusal('certificationHeld', 'Sam already holds Hand tools.'));

        $this->call('POST', self::PAGE.'/grant', ['certificationIds' => [A::id('orientation'), A::id('tools')], 'note' => 'Typed note.', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertRedirect('http://localhost'.self::PAGE.'/grant');
        $this->api->forgetAnswers();
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 200, $this->newMember([$this->holding('orientation', 'Orientation', 'current')]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([$this->certification('orientation', 'Orientation'), $this->certification('tools', 'Hand tools')]));

        $this->get(self::PAGE.'/grant')->assertOk()
            ->assertSeeInOrder(['This grants Hand tools.', 'Granted: Orientation. Sam already holds Hand tools.', 'Typed note.'], false)
            ->assertDontSee('value="'.A::id('orientation').'"', false);
        $this->assertCount(2, $this->api->callsTo('POST', self::GRANTS), 'It stopped at the refusal.');
    }

    public function test_a_grant_refused_for_requirements_not_met_lands_on_the_confirm_with_its_words_and_nothing_says_it_was_granted(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptReads([]);
        $this->api->answer('POST', self::GRANTS, 422, ['error' => [
            ...A::refusal('requirementsNotMet', 'You can\'t grant Orientation until this person has: an ID check, an access card.')['error'],
            'certifications' => [['id' => A::id('orientation'), 'name' => 'Orientation', 'unmetRequirements' => [
                ['type' => 'identityCheck', 'document' => null, 'accepts' => null],
                ['type' => 'credential', 'document' => null, 'accepts' => 'accessCard'],
            ]]],
        ]]);

        $this->call('POST', self::PAGE.'/grant', ['certificationIds' => [A::id('orientation'), A::id('tools')], 'note' => 'Typed note.', 'idempotencyKey' => str_repeat('c', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertRedirect('http://localhost'.self::PAGE.'/grant');
        $this->api->forgetAnswers();
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 200, $this->newMember([]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([$this->certification('orientation', 'Orientation'), $this->certification('tools', 'Hand tools')]));

        $confirm = $this->get(self::PAGE.'/grant')->assertOk();

        $confirm->assertSee('You can&#039;t grant Orientation until this person has: an ID check, an access card.', false)->assertDontSee('Granted');
        $this->assertCount(1, $this->api->callsTo('POST', self::GRANTS), 'It stopped at the refusal.');
    }

    public function test_the_tool_never_sends_a_grant_past_the_requirements(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptReads([]);
        $this->api->answer('POST', self::GRANTS, 422, A::refusal('requirementsNotMet', 'You can\'t grant Orientation until this person has: an ID check.'));

        $this->call('POST', self::PAGE.'/grant', ['certificationIds' => [A::id('orientation')], 'note' => 'Typed note.', 'idempotencyKey' => str_repeat('d', 32), 'overrideUnmetRequirements' => '1'], [], [], InPlace::fromModal('http://localhost'.self::PAGE));

        $calls = $this->api->callsTo('POST', self::GRANTS);
        $this->assertCount(1, $calls);
        $this->assertIsArray($calls[0]['body']);
        $this->assertArrayNotHasKey('overrideUnmetRequirements', $calls[0]['body'], 'The onboarding tool is blocked by what is missing and has no way round it.');
    }

    public function test_a_reauthentication_asked_before_anything_is_granted_draws_the_dialog(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptReads([]);
        $this->api->answer('POST', self::GRANTS, 403, A::refusal('reauthenticationNeeded', 'Confirm it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $this->from(self::PAGE)->post(self::PAGE.'/grant', ['certificationIds' => [A::id('orientation'), A::id('tools')], 'note' => 'Onboarded after the tour.', 'idempotencyKey' => str_repeat('c', 32)])
            ->assertRedirect(self::PAGE);
        $this->scriptPage();
        $page = $this->get(self::PAGE);

        self::assertPortalPage($page);
        $page->assertSee('data-testid="confirmDialog"', false)->assertSee('action="/portal/onboarding/'.self::NEW_MEMBER.'/grant"', false);
        $this->assertCount(1, $this->api->callsTo('POST', self::GRANTS), 'The one call was refused, and nothing was granted.');
    }

    public function test_grant_sends_nothing_for_a_certification_that_is_not_required_or_already_held(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptReads([$this->holding('tools', 'Hand tools', 'current')]);
        $this->api->answer('POST', self::GRANTS, 200, $this->holding('orientation', 'Orientation', 'current'));

        $this->call('POST', self::PAGE.'/grant', ['certificationIds' => [A::id('laser'), A::id('tools'), A::id('orientation')], 'note' => 'Onboarded after the tour.', 'idempotencyKey' => str_repeat('d', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent();

        $calls = $this->api->callsTo('POST', self::GRANTS);
        $this->assertCount(1, $calls, 'A certification not required to enter, or held, is not granted.');
        $this->assertSame(A::id('orientation'), $calls[0]['body']['certificationId'] ?? null);
    }

    public function test_the_confirm_with_nothing_left_to_grant_says_so_with_close_and_no_grant(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 200, $this->newMember([$this->holding('orientation', 'Orientation', 'current')]));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([$this->certification('orientation', 'Orientation')]));

        $form = $this->get(self::PAGE.'/grant');

        self::assertPortalPage($form);
        $form->assertSeeInOrder(['Grant', ShowGrant::NOTHING_LEFT, 'data-mh-modal-close>Close</a>'], false)
            ->assertDontSee('data-testid="grantOrientationForm"', false)->assertDontSee('>Grant</button>', false);
    }

    /**
     * Script the reads a press of Grant makes again: the person with their certifications, and what
     * entering requires, Orientation and Hand tools.
     *
     * @param  list<array<string, mixed>>  $holdings  The person's certifications.
     */
    private function scriptReads(array $holdings): void
    {
        $this->api->answer('GET', self::PERSON, 200, $this->newMember($holdings));
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([$this->certification('orientation', 'Orientation'), $this->certification('tools', 'Hand tools')]));
    }

    /**
     * Script the person's page, for a person who onboards signed in: the person, with their ID check on record
     * unless said, what entering requires, the orientation unless said, and what that requires of them, as the
     * server answers it, the ID check met unless said.
     *
     * @param  list<string>  $permissions  What the person who onboards holds.
     * @param  list<array<string, mixed>>  $holdings  The person's certifications.
     * @param  ?list<array<string, mixed>>  $requirements  What is required, in order; null for the ID check, met.
     * @param  array<string, string>  $certifications  What entering requires, names by their id's word.
     * @param  ?list<array<string, mixed>>  $checks  The person's ID checks; null where the read does not give them.
     * @param  bool  $refused  Whether the read of what is required is refused.
     * @param  bool  $keep  Whether the answers scripted already are kept, and answer first.
     */
    private function scriptPage(array $permissions = self::ONBOARDS, array $holdings = [], ?array $requirements = null, array $certifications = ['orientation' => 'Orientation'], ?array $checks = [], bool $refused = false, bool $keep = false): void
    {
        if (! $keep) {
            $this->api->forgetAnswers();
        }
        $this->signInAsMember(permissions: $permissions);
        $person = $this->newMember($holdings, $checks === [] ? [['id' => A::id('check'), 'etag' => '"r675a58b9a02f28f567866325f4d0069b"', 'personId' => self::NEW_MEMBER, 'documentType' => 'drivingLicense',
            'checkedBy' => ['id' => A::id('admin'), 'etag' => '"r82bb1f9698893c637a0e7dabbf3e1baf"', 'name' => 'Sample Admin'], 'checkedAt' => $this->now->format(C::MOMENT)]] : ($checks ?? []));
        if ($checks === null) {
            unset($person['included']['identityChecks']);
        }
        $this->api->answer('GET', self::PERSON, 200, $person);
        $summaries = array_map(static fn (string $word, string $name): array => ['id' => A::id($word), 'etag' => '"rcebc1f09cdc56a2d58733caa8d4de3ce"', 'name' => $name], array_keys($certifications), $certifications);
        if (! $keep) {
            $this->api->answer('GET', '/api/v1/certifications', 200, A::list(array_map(fn (string $word, string $name): array => $this->certification($word, $name), array_keys($certifications), $certifications)));
        }
        $this->api->answer('GET', self::PERSON.'/requirements', ...($refused ? [503, A::refusal('unavailable', 'The member system is not answering.')] : [200, R::list(self::NEW_MEMBER, $requirements ?? [R::identityCheck(true)], $summaries)]));
        $this->api->fallback('GET', self::PERSON.'/photo', 404, A::refusal('notFound', 'There is no such photo.'));
    }

    /**
     * The person as the onboarding pages read them.
     *
     * @param  list<array<string, mixed>>  $holdings  Their certifications.
     * @param  list<array<string, mixed>>  $checks  Their ID checks.
     * @return array<string, mixed>
     */
    private function newMember(array $holdings, array $checks = []): array
    {
        return self::personAnswer(self::NEW_MEMBER, [
            'displayName' => 'Sam', 'legalName' => 'Samuel Sample', 'legalNameLocked' => $checks !== [], 'privatePhoto' => null, 'standing' => 'good', 'guardians' => [],
            'included' => ['agreements' => A::list([]), 'identityChecks' => A::list($checks), 'certificationHoldings' => A::list($holdings), 'signatureRequests' => A::list([])],
            'includable' => ['agreements', 'identityChecks', 'certificationHoldings', 'signatureRequests'],
            'includeWaiting' => [],
        ]);
    }

    /**
     * A certification required to enter.
     *
     * @param  string  $word  Its id's word.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private function certification(string $word, string $name): array
    {
        return ['id' => A::id($word), 'etag' => '"rcebc1f09cdc56a2d58733caa8d4de3ce"', 'name' => $name, 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false, 'levels' => ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'], 'permissionsApart' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    /**
     * The person's holding of a certification, granted now by an admin.
     *
     * @param  string  $word  The certification's id's word.
     * @param  string  $name  Its name.
     * @param  string  $state  Where the holding stands.
     * @return array<string, mixed>
     */
    private function holding(string $word, string $name, string $state): array
    {
        $at = $this->now->format(C::MOMENT);

        return ['id' => A::id('holding'), 'etag' => '"r0947cbf9e3a2d272d30b24cd041ef5a2"', 'person' => ['id' => self::NEW_MEMBER, 'etag' => '"r2f481a6e0fa0957f4683f460ed7272f8"', 'name' => 'Sam'], 'certification' => ['id' => A::id($word), 'etag' => '"rcebc1f09cdc56a2d58733caa8d4de3ce"', 'name' => $name],
            'state' => $state, 'validFrom' => $this->now->format('Y-m-d'), 'validUntil' => null, 'renewableFrom' => null, 'renewableUntil' => null,
            'documents' => [], 'lastGrant' => ['id' => A::id('grant'), 'etag' => '"ra09402e7616d7b9e2af16ae8784af45a"', 'method' => 'hand', 'grantedBy' => ['id' => A::id('admin'), 'etag' => '"r82bb1f9698893c637a0e7dabbf3e1baf"', 'name' => 'Sample Admin'], 'note' => null, 'grantedAt' => $at, 'periodStartsOn' => $this->now->format('Y-m-d'), 'sourceEvent' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'neededBy' => [], 'createdAt' => $at, 'updatedAt' => $at];
    }
}
