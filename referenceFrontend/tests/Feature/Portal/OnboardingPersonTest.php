<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson;
use App\Http\Middleware\AnswerModal;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\CourseAnswers;
use Tests\Support\InPlace;
use Tests\Support\RequirementAnswers as R;

/**
 * A person's onboarding (docs/design.md MEM-22, MEM-13, MEM-18, AGR-5, CERT-15, ACC-30, POR-12), with the client
 * faked: the page's reads; its head, with the photo and both names and nothing else of the record; each
 * step of what the orientation requires as the server says it is met, with who did it and when where the record
 * is read; the orientation and its requirements left out where entering requires nothing; each step's button
 * drawn disabled without its permission; and each step's
 * form, its call and its answer, sent from the modal, after which the page read again holds the head and
 * the steps with the new state and the notice. Opened from a class, "Back to {class}" above the steps,
 * which a page opened from the tool's own first page does not draw.
 */
final class OnboardingPersonTest extends PortalTestCase
{
    /** The person onboarded. */
    private const string NEW_MEMBER = 'newMemberxxxxxxxxxxxxx';

    /** Their page. */
    private const string PAGE = '/portal/onboarding/'.self::NEW_MEMBER;

    /** Their record on the API. */
    private const string PERSON = '/api/v1/people/'.self::NEW_MEMBER;

    /** What a person who onboards holds. */
    private const array ONBOARDS = ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.agreementSignature.view', 'members.agreementSignature.edit', 'members.paperSignature.create', 'members.signatureRequest.create', 'members.signatureRequest.view', 'members.identityCheck.view',
        'members.identityCheck.create', 'members.privatePhoto.edit', 'certifications.certificationHolding.view', 'certifications.certificationHolding.create'];

    /** A picture's bytes. */
    private const string PICTURE = "\x89PNG\r\n\x1a\nsample";

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
    }

    /**
     * The person as the onboarding page reads them, with their agreements, ID checks and certifications.
     *
     * @param  list<array<string, mixed>>  $agreements  Where they stand in each agreement.
     * @param  list<array<string, mixed>>  $checks  Their ID checks, newest first.
     * @param  list<array<string, mixed>>  $holdings  Their certifications.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private static function newMember(array $agreements = [], array $checks = [], array $holdings = [], array $fields = []): array
    {
        return self::personAnswer(self::NEW_MEMBER, [
            'displayName' => 'Sam',
            'legalName' => 'Samuel Sample',
            'email' => 'sam@example.org',
            'phone' => '+15555550142',
            'legalNameLocked' => false,
            'privatePhoto' => null,
            'standing' => 'good',
            'guardians' => [],
            'included' => ['agreements' => A::list($agreements), 'identityChecks' => A::list($checks), 'certificationHoldings' => A::list($holdings)],
            'includable' => ['agreements', 'identityChecks', 'certificationHoldings'],
            'includeWaiting' => [],
            ...$fields,
        ]);
    }

    /**
     * Where the person stands in an agreement titled Agreement.
     *
     * @param  bool  $current  Whether they are current in it.
     * @param  list<array<string, mixed>>  $signatures  Their signatures, newest first.
     * @return array<string, mixed>
     */
    private static function agreement(bool $current, array $signatures = []): array
    {
        return ['etag' => '"r80b4926942b543b4471644835d655e77"', 'personId' => self::NEW_MEMBER, 'documentId' => 'releasexxxxxxxxxxxxxxx', 'title' => 'Release', 'currentVersionNumber' => 3, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null, 'signatures' => $signatures];
    }

    /**
     * A signature of the agreement.
     *
     * @param  string  $place  Where it was signed.
     * @param  string  $at  When.
     * @return array<string, mixed>
     */
    private static function signature(string $place, string $at): array
    {
        return ['id' => A::id('signature'), 'etag' => '"ra47d1f63cc4feafa665d1e5698daccad"', 'personId' => self::NEW_MEMBER, 'documentId' => 'releasexxxxxxxxxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person', 'place' => $place,
            'credentialType' => null, 'nameAsSigned' => 'Samuel Sample', 'signedAt' => $at, 'voided' => false, 'hasScan' => false, 'counts' => true];
    }

    /**
     * A certification required to enter.
     *
     * @return array<string, mixed>
     */
    private function orientationCertification(): array
    {
        return ['id' => A::id('orientation'), 'etag' => '"r748e59a7a8ff484c13e6951266ee7c38"', 'name' => 'Orientation', 'description' => '', 'area' => null, 'validityDays' => null, 'validityAppliesFrom' => null,
            'renewalOpensDays' => 60, 'renewableDaysAfterExpiry' => 90, 'renewalMethods' => [], 'course' => null, 'refresherCourse' => null,
            'grantedByHand' => true, 'removesFromCourseChannel' => false, 'levels' => ['members' => 'none', 'money' => 'none', 'events' => 'none', 'certifications' => 'none', 'access' => 'none', 'messages' => 'none', 'reports' => 'none', 'system' => 'none'], 'permissionsApart' => [], 'permissionsWithin' => 'everywhere', 'documents' => [], 'requirements' => [], 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT];
    }

    /**
     * The person's holding of the orientation, granted at a moment by an admin.
     *
     * @param  string  $at  When it was granted.
     * @return array<string, mixed>
     */
    private function orientationHolding(string $at): array
    {
        return ['id' => A::id('holding'), 'etag' => '"r18594a2453ebcf6c640a9d7ecf64e2dd"', 'person' => ['id' => self::NEW_MEMBER, 'etag' => '"ra58df5f375f992e4183e78b009807856"', 'name' => 'Sam'], 'certification' => ['id' => A::id('orientation'), 'etag' => '"r748e59a7a8ff484c13e6951266ee7c38"', 'name' => 'Orientation'],
            'state' => 'current', 'validFrom' => $this->now->format('Y-m-d'), 'validUntil' => null, 'renewableFrom' => null, 'renewableUntil' => null,
            'documents' => [], 'lastGrant' => ['id' => A::id('grant'), 'etag' => '"r77ab5ad916ab8d9763ebb47b4416ad10"', 'method' => 'hand', 'grantedBy' => ['id' => A::id('admin'), 'etag' => '"rb245feecb423200b8b7a58525fde8937"', 'name' => 'Sample Admin'], 'note' => null, 'grantedAt' => $at, 'periodStartsOn' => $this->now->format('Y-m-d'), 'sourceEvent' => null, 'unmetRequirements' => null],
            'refresher' => null, 'revocation' => null, 'neededBy' => [], 'createdAt' => $at, 'updatedAt' => $at];
    }

    /**
     * Script the page's reads from the start, for a person who onboards signed in.
     *
     * @param  array<string, mixed>  $person  The person, as read.
     * @param  bool  $required  Whether entering requires the orientation.
     * @param  list<string>  $permissions  What the person who onboards holds.
     */
    private function scriptPage(array $person, bool $required = true, array $permissions = self::ONBOARDS): void
    {
        $this->api->forgetAnswers();
        $this->signInAsMember(permissions: $permissions);
        $this->api->answer('GET', self::PERSON, 200, $person);
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list($required ? [$this->orientationCertification()] : []));
        if ($required) {
            $this->api->answer('GET', self::PERSON.'/requirements', 200, self::requirementsOf($person));
        }
        $this->api->answerFile('GET', self::PERSON.'/privatePhoto', self::PICTURE, 'image/png', 'photo.png');
    }

    /**
     * What the orientation requires of the person as the server answers it: the agreement, met where the read says
     * they are current in it, and the ID check, met where a check is on record, each from the area at the top.
     *
     * @param  array<string, mixed>  $person  The person, as read.
     * @return array<string, mixed>
     */
    private static function requirementsOf(array $person): array
    {
        $current = false;
        foreach ($person['included']['agreements']['items'] ?? [] as $agreement) {
            $current = $current || ($agreement['documentId'] === 'releasexxxxxxxxxxxxxxx' && $agreement['current']);
        }

        return R::list(self::NEW_MEMBER, [R::agreement('releasexxxxxxxxxxxxxxx', 'Release', $current), R::identityCheck(($person['included']['identityChecks']['items'] ?? []) !== [])]);
    }

    /**
     * A moment today, at a time where the organization is.
     *
     * @param  string  $time  The time, as `H:i`.
     */
    private function today(string $time): string
    {
        return $this->now->setTimeFromTimeString($time)->format('Y-m-d\TH:i:s\Z');
    }

    public function test_with_no_private_photo_the_head_reads_the_persons_own_photo_only_where_the_record_says_there_is_one(): void
    {
        $this->scriptPage(self::newMember(fields: ['hasPhoto' => true]));
        $this->api->answerFile('GET', self::PERSON.'/photo', self::PICTURE.'own', 'image/png', 'photo.png');
        $with = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::HEAD);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'));
        $this->scriptPage(self::newMember());

        $without = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::HEAD);

        $this->assertStringContainsString('src="data:image/png;base64,'.base64_encode(self::PICTURE.'own').'"', $with);
        $this->assertStringNotContainsString('<img', $without);
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/photo'), 'The record says there is none the second time, so none is asked for.');
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/privatePhoto'));
    }

    public function test_the_page_reads_the_person_once_with_what_the_steps_need_and_draws_both_names_the_photo_and_the_standing_and_nothing_else(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptPage(self::newMember(fields: ['privatePhoto' => ['takenAt' => $this->today('10:03'), 'takenBy' => ['id' => A::id('admin'), 'etag' => '"rb245feecb423200b8b7a58525fde8937"', 'name' => 'Sample Admin']]]));

        $page = $this->get(self::PAGE);
        self::assertPortalPage($page);

        $this->assertSame(['include' => 'agreements,identityChecks,accessCards,certificationHoldings,signatureRequests'], $this->api->callsTo('GET', self::PERSON)[0]['query']);
        $this->assertSame(['requiredToEnter' => 'true', 'limit' => '200'], $this->api->callsTo('GET', '/api/v1/certifications')[0]['query']);
        $this->assertSame(['certificationId' => A::id('orientation')], $this->api->callsTo('GET', self::PERSON.'/requirements')[0]['query'], 'What the orientation requires, as Grant will grant it.');
        $this->assertCount(1, $this->api->callsTo('GET', self::PERSON.'/privatePhoto'));
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/photo'), 'The own photo is read only where there is no private photo.');
        $head = InPlace::part((string) $page->getContent(), ShowOnboardingPerson::HEAD);
        $this->assertStringContainsString('src="data:image/png;base64,'.base64_encode(self::PICTURE).'"', $head);
        $this->assertStringContainsString('data-testid="onboardingDisplayName">Sam</p>', $head);
        $this->assertStringContainsString('data-testid="onboardingLegalName">Legal name: Samuel Sample</p>', $head);
        $this->assertStringContainsString('Good standing', $head);
        $page->assertDontSee('sam@example.org')->assertDontSee('+15555550142')->assertDontSee('1 Sample Street');
    }

    public function test_each_step_to_do_says_so_and_its_button_opens_its_form_in_the_modal_naming_the_parts_it_redraws(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptPage(self::newMember([self::agreement(false)]));

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="onboardingCount">0 of 4 done</p>', $steps);
        $this->assertStringContainsString('<span class="mh-onboarding__name">Release</span>', $steps, 'The agreement\'s step is titled by the agreement.');
        $this->assertStringContainsString('data-testid="stepAgreementLine">Not signed yet.</span>', $steps);
        $this->assertStringContainsString('data-testid="stepAgreementAction" data-mh-target="'.ShowOnboardingPerson::CODE_AND_STEPS.'">', $steps);
        $this->assertStringContainsString('name="documentId" value="releasexxxxxxxxxxxxxxx"', $steps);
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'/paperSignatures/new?documentId=releasexxxxxxxxxxxxxxx" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::STEPS.'" data-testid="stepAgreementMore2">Record paper signature</a>', $steps);
        $this->assertStringContainsString('data-testid="stepIdentityLine">Not checked yet.</span>', $steps);
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'/identityChecks/new" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::HEAD_AND_STEPS.'" data-testid="stepIdentityAction">Check ID</a>', $steps);
        $this->assertStringContainsString('data-testid="stepPhotoLine">Not taken yet. It is not required.</span>', $steps);
        $this->assertStringContainsString('href="http://localhost'.self::PAGE.'/privatePhoto/edit" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::HEAD_AND_STEPS.'" data-testid="stepPhotoAction">Take photo</a>', $steps);
        $this->assertStringContainsString('data-testid="stepOrientationLine">Not granted yet: ', $steps);
        $this->assertStringContainsString('disabled="" title="Still needed: Release and ID check." data-testid="stepOrientationAction">Grant', $steps, 'Grant waits on every requirement not met.');
    }

    public function test_each_step_done_reads_who_did_it_and_when_from_its_record(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $earlier = $this->now->modify('-3 days')->format('Y-m-d\TH:i:s\Z');
        $this->scriptPage(self::newMember(
            [self::agreement(true, [self::signature('onboarding', $this->today('09:58')), self::signature('paper', $earlier)])],
            [['id' => A::id('check'), 'etag' => '"r328760fd25306d446c5f8f4b93899a08"', 'personId' => self::NEW_MEMBER, 'documentType' => 'drivingLicense', 'checkedBy' => ['id' => A::id('admin'), 'etag' => '"rb245feecb423200b8b7a58525fde8937"', 'name' => 'Sample Admin'], 'checkedAt' => $earlier]],
            [$this->orientationHolding($this->today('10:06'))],
            ['privatePhoto' => ['takenAt' => $this->today('10:03'), 'takenBy' => null]],
        ));

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="onboardingCount">4 of 4 done</p>', $steps);
        $this->assertStringContainsString('data-testid="stepAgreementLine">Signed at 9:58, on their phone.</span>', $steps);
        $this->assertStringNotContainsString('stepAgreementAction', $steps, 'Nothing is left to sign.');
        $this->assertStringContainsString('data-testid="stepIdentityLine">ID checked on '.$this->now->modify('-3 days')->format('F j, Y').' by Sample Admin · Driving license</span>', $steps);
        $this->assertStringContainsString('data-testid="stepPhotoLine">Photo taken at 10:03</span>', $steps, 'Nobody is named where the server names nobody.');
        $this->assertStringContainsString('data-testid="stepPhotoAction">Replace</a>', $steps);
        $this->assertStringContainsString('data-testid="stepOrientationLine">Granted at 10:06 by Sample Admin</span>', $steps);
    }

    public function test_a_agreement_signed_at_a_check_in_tablet_names_the_place_alone(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptPage(self::newMember([self::agreement(true, [[...self::signature('checkInTablet', $this->today('09:58')), 'credentialType' => 'badge', 'pointedBy' => ['id' => A::id('pointer'), 'etag' => '"rc3a0605772b910e5bb6294d42b7adc25"', 'name' => 'Pointing Instructor']]])]));

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="stepAgreementLine">Signed at 9:58, at a check-in tablet.</span>', $steps);
        $this->assertStringNotContainsString('shown', $steps, 'The credential is the admin\'s card\'s alone.');
        $this->assertStringNotContainsString('Pointing Instructor', $steps, 'Who pointed the tablet is the admin\'s card\'s alone.');
    }

    public function test_opened_from_a_class_the_page_leads_back_to_it_above_the_steps(): void
    {
        $this->scriptPage(self::newMember([self::agreement(false)]));
        $event = C::event('tourClass', 'New member tour', $this->now->setTime(18, 0));
        $this->api->answer('GET', '/api/v1/events/'.A::id('tourClass'), 200, $event);
        $this->api->answer('GET', '/api/v1/courses/'.A::id('course'), 200, CourseAnswers::course('course'));

        $html = (string) $this->get(self::PAGE.'?'.ShowOnboardingPerson::FROM_CLASS.'='.A::id('tourClass').'&'.ShowOnboardingPerson::FROM_MEETING.'='.A::id('tourClassm0'))->assertOk()->getContent();

        $back = 'href="http://localhost/portal/teaching/'.A::id('tourClass').'/meetings/'.A::id('tourClassm0').'" data-testid="onboardingBackToClass">';
        $this->assertStringContainsString($back, $html);
        $this->assertMatchesRegularExpression('#data-testid="onboardingBackToClass">.*?Back to New member tour</a>.*id="onboardingSteps"#s', $html);
    }

    public function test_a_class_the_server_refuses_or_a_malformed_id_leads_back_to_no_class(): void
    {
        $this->scriptPage(self::newMember([self::agreement(false)]));
        $this->api->answer('GET', '/api/v1/events/'.A::id('hiddenClass'), 404, A::refusal('notFound', 'There is no such event.'));

        $this->get(self::PAGE.'?'.ShowOnboardingPerson::FROM_CLASS.'='.A::id('hiddenClass'))->assertOk()->assertDontSee('data-testid="onboardingBackToClass"', false);
        $this->get(self::PAGE.'?'.ShowOnboardingPerson::FROM_CLASS.'=not-an-id')->assertOk()->assertDontSee('data-testid="onboardingBackToClass"', false);

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/events/'.A::id('hiddenClass')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/not-an-id'), 'A malformed id is never read.');
    }

    public function test_opened_from_the_tools_first_page_it_leads_back_to_no_class(): void
    {
        $this->scriptPage(self::newMember([self::agreement(false)]));

        $this->get(self::PAGE)->assertOk()->assertDontSee('data-testid="onboardingBackToClass"', false)->assertDontSee('Back to', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/events/'.A::id('tourClass')));
    }

    public function test_the_orientation_is_not_drawn_where_entering_requires_nothing(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->scriptPage(self::newMember(), false);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringContainsString('data-testid="onboardingCount">0 of 1 done</p>', $steps, 'Nothing is required, so the private photo is the one step.');
        $this->assertStringNotContainsString('stepOrientation', $steps);
        $this->assertStringNotContainsString('stepAgreement', $steps);
        $this->assertSame([], $this->api->callsTo('GET', self::PERSON.'/requirements'), 'Nothing is to grant, so nothing is asked of what it requires.');
    }

    public function test_each_steps_button_is_drawn_disabled_without_its_permission(): void
    {
        $this->scriptPage(self::newMember([self::agreement(false)]), permissions: ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.agreementSignature.view', 'members.identityCheck.view', 'certifications.certificationHolding.view']);

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'stepAgreementAction');
        self::assertControlDisabled($page, 'stepIdentityAction');
        self::assertControlDisabled($page, 'stepPhotoAction');
    }

    public function test_for_a_caller_not_shown_ages_the_question_is_not_asked_up_front_and_is_asked_after_age_needed(): void
    {
        $unshown = array_diff_key(self::newMember([self::agreement(false)], fields: ['dateOfBirth' => null]), ['under18' => true]);
        $this->scriptPage($unshown, permissions: [...self::ONBOARDS, 'members.dateOfBirth.edit', 'members.legalName.edit']);
        $before = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->api->answer('POST', self::PERSON.'/signatureRequests', 422, A::refusal('ageNeeded', 'Say whether Sam is 18 or older, or under 18, first.'));
        $this->call('POST', self::PAGE.'/signatureRequests', ['delivery' => 'code', 'documentId' => 'releasexxxxxxxxxxxxxxx', 'idempotencyKey' => str_repeat('c', 32)], [], [], InPlace::pressed(ShowOnboardingPerson::CODE_AND_STEPS, 'http://localhost'.self::PAGE));
        $this->scriptPage($unshown, permissions: [...self::ONBOARDS, 'members.dateOfBirth.edit', 'members.legalName.edit']);
        $after = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::CODE_AND_STEPS))->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertStringNotContainsString('18 or older?', $before);
        $this->assertStringContainsString('Show code to sign', $before);
        $this->assertStringContainsString('data-testid="stepAgreementLine">Is Sam 18 or older?</span>', $after);
        foreach (['adult' => '18 or older', 'under18' => 'Under 18'] as $value => $words) {
            $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost'.self::PAGE.'/statedAge" data-testid="stepAgreementAge'.ucfirst($value).'" data-mh-target="'.ShowOnboardingPerson::STEPS.'">.*?name="_method" value="PUT".*?name="statedAge" value="'.$value.'".*?>'.$words.'</button>#s', $after);
        }
        $this->assertStringNotContainsString('Email the link', $after);
        $this->assertStringContainsString('Record paper signature', $after);
    }

    public function test_under_18_saves_the_age_and_the_step_then_says_both_parts_are_needed_and_which_is_still_to_sign(): void
    {
        $this->signInAsMember(permissions: [...self::ONBOARDS, 'members.dateOfBirth.edit', 'members.legalName.edit']);
        $this->api->answer('PATCH', self::PERSON, 200, self::newMember(fields: ['dateOfBirth' => null, 'statedAge' => 'under18', 'under18' => true]));

        $this->call('PUT', self::PAGE.'/statedAge', ['etag' => self::MEMBER_TAG, 'statedAge' => 'under18'], [], [], InPlace::pressed(ShowOnboardingPerson::STEPS, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $this->assertSame(['statedAge' => 'under18'], $this->api->callsTo('PATCH', self::PERSON)[0]['body']);

        $this->scriptPage(self::newMember([[...self::agreement(false), 'stillToSign' => ['person', 'guardian'], 'signers' => ['person', 'guardian']]], fields: ['dateOfBirth' => null, 'statedAge' => 'under18', 'under18' => true]), permissions: [...self::ONBOARDS, 'members.dateOfBirth.edit', 'members.legalName.edit']);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::STEPS))->assertOk()->getContent();
        $steps = InPlace::part($html, ShowOnboardingPerson::STEPS);
        $this->assertStringContainsString('Not signed yet. Both Sam and a parent or guardian sign. Still to sign: Sam and a parent or guardian.', $steps);
        $this->assertStringContainsString('Show code to sign', $steps);
        $this->assertStringContainsString('Saved: under 18.', $html);

        $this->scriptPage(self::newMember([[...self::agreement(false), 'stillToSign' => ['guardian'], 'signers' => ['person', 'guardian']]], fields: ['dateOfBirth' => null, 'statedAge' => 'under18', 'under18' => true]));
        $this->assertStringContainsString('Still to sign: a parent or guardian.', InPlace::part((string) $this->get(self::PAGE)->getContent(), ShowOnboardingPerson::STEPS), 'The row follows the request as the steps are read again.');
    }

    public function test_18_or_older_saves_the_age_and_the_step_is_then_drawn_as_for_an_adult(): void
    {
        $this->signInAsMember(permissions: [...self::ONBOARDS, 'members.dateOfBirth.edit', 'members.legalName.edit']);
        $this->api->answer('PATCH', self::PERSON, 200, self::newMember(fields: ['dateOfBirth' => null, 'statedAge' => 'adult', 'under18' => false]));

        $this->call('PUT', self::PAGE.'/statedAge', ['etag' => self::MEMBER_TAG, 'statedAge' => 'adult'], [], [], InPlace::pressed(ShowOnboardingPerson::STEPS, 'http://localhost'.self::PAGE))->assertNoContent();
        $this->assertSame(['statedAge' => 'adult'], $this->api->callsTo('PATCH', self::PERSON)[0]['body']);

        $this->scriptPage(self::newMember([self::agreement(false)], fields: ['dateOfBirth' => null, 'statedAge' => 'adult', 'under18' => false]));
        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        $this->assertStringContainsString('data-testid="stepAgreementLine">Not signed yet.</span>', $steps);
        $this->assertStringContainsString('Show code to sign', $steps);
    }

    public function test_the_answers_are_drawn_disabled_without_the_permission_and_a_refusal_is_drawn_in_the_row(): void
    {
        $this->scriptPage(self::newMember([self::agreement(false)], fields: ['dateOfBirth' => null, 'statedAge' => null, 'under18' => null]));
        $this->api->answer('POST', self::PERSON.'/signatureRequests', 422, A::refusal('ageNeeded', 'Say whether Sam is 18 or older, or under 18, first.'));
        $this->post(self::PAGE.'/signatureRequests', ['delivery' => 'code', 'documentId' => 'releasexxxxxxxxxxxxxxx', 'idempotencyKey' => str_repeat('c', 32)]);
        $page = $this->get(self::PAGE)->assertOk();
        self::assertControlDisabled($page, 'stepAgreementAgeAdult');
        self::assertControlDisabled($page, 'stepAgreementAgeUnder18');

        $words = 'You can\'t change the age on your own record.';
        $this->api->answer('PATCH', self::PERSON, 422, A::refusal('ownRecord', $words));
        $this->call('PUT', self::PAGE.'/statedAge', ['etag' => self::MEMBER_TAG, 'statedAge' => 'adult'], [], [], InPlace::pressed(ShowOnboardingPerson::STEPS, 'http://localhost'.self::PAGE))->assertRedirect('http://localhost'.self::PAGE);
        $this->scriptPage(self::newMember([self::agreement(false)], fields: ['dateOfBirth' => null, 'statedAge' => null, 'under18' => null]), permissions: [...self::ONBOARDS, 'members.dateOfBirth.edit', 'members.legalName.edit']);
        $steps = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::STEPS))->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        $this->assertStringContainsString('data-testid="stepAgreementRefusal">', $steps);
        $this->assertStringContainsString($words, $steps);
    }

    public function test_record_paper_signature_offers_the_agreement_its_step_names_and_sends_the_current_version_from_the_modal(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 200, self::newMember([['etag' => '"rf2f5c58c16a22a0ebab682888a3c5e4f"', ...self::agreement(false), 'signers' => ['person', 'guardian'], 'stillToSign' => ['person', 'guardian']], self::agreement(true) + ['etag' => '"re8ab68494cd9362d0dc99048ae650746"', 'documentId' => 'rulesxxxxxxxxxxxxxxxxx', 'title' => 'House rules']], fields: ['guardians' => [['id' => A::id('guardian'), 'etag' => '"rfbd111a4d1a8b773e1353b1b565f30d0"', 'name' => 'Sample Guardian']]]));

        $form = $this->get(self::PAGE.'/paperSignatures/new?documentId=releasexxxxxxxxxxxxxxx');
        self::assertPortalPage($form);
        $form->assertSeeInOrder(['Record paper signature', 'For Sam.', 'Agreement', 'Release', 'Signed on', 'value="'.$this->now->format('Y-m-d').'"', "The member's signature", 'Name as signed', "A parent or guardian's signature", 'Not on record', 'Sample Guardian', 'Name as signed', 'Record it'], false)
            ->assertDontSee('House rules');

        $this->api->answer('POST', self::PERSON.'/paperSignatures', 201, ['items' => [self::signature('paper', $this->today('11:00'))]]);
        $this->call('POST', self::PAGE.'/paperSignatures', ['documentId' => 'releasexxxxxxxxxxxxxxx', 'versions' => ['releasexxxxxxxxxxxxxxx' => '3'], 'signedOn' => $this->now->format('Y-m-d'), 'minor' => '1', 'nameAsSigned' => 'Samuel Sample', 'guardianPersonId' => '', 'guardianNameAsSigned' => '', 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::fromModal(self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);

        $call = $this->api->callsTo('POST', self::PERSON.'/paperSignatures')[0];
        $this->assertSame(['documentId' => 'releasexxxxxxxxxxxxxxx', 'versionNumber' => 3, 'signedOn' => $this->now->format('Y-m-d'), 'nameAsSigned' => 'Samuel Sample'], $call['body'], 'The guardian\'s part left empty is left out.');
        $this->assertSame(str_repeat('a', 32), $call['headers']['Idempotency-Key'] ?? null);
        $this->scriptPage(self::newMember([self::agreement(true, [self::signature('paper', $this->today('11:00'))])]));
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::STEPS))->assertOk()->getContent();
        $this->assertStringContainsString('Signed at 11:00, on paper.', InPlace::part($html, ShowOnboardingPerson::STEPS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Paper signature recorded.</div>', $html);
    }

    public function test_for_a_caller_not_shown_ages_record_paper_signature_draws_its_parts_from_the_agreements_signers(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $unshown = static fn (array $signers): array => array_diff_key(self::newMember([[...self::agreement(false), 'signers' => $signers, 'stillToSign' => $signers]], fields: ['dateOfBirth' => null]), ['under18' => true]);
        $this->api->answer('GET', self::PERSON, 200, $unshown(['person', 'guardian']));
        $this->api->answer('GET', self::PERSON, 200, $unshown(['person']));

        $two = $this->get(self::PAGE.'/paperSignatures/new?documentId=releasexxxxxxxxxxxxxxx')->assertOk();
        $one = $this->get(self::PAGE.'/paperSignatures/new?documentId=releasexxxxxxxxxxxxxxx')->assertOk();

        $two->assertSeeInOrder(["The member's signature", "A parent or guardian's signature", 'Record it'], false);
        $one->assertSeeInOrder(['Signed on', 'Name as signed', 'Record it'])->assertDontSee("A parent or guardian's signature", false);
    }

    public function test_a_minors_paper_with_the_members_part_left_empty_sends_the_guardians_part_alone(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $guardian = A::id('guardian');
        $this->api->answer('POST', self::PERSON.'/paperSignatures', 201, ['items' => [['etag' => '"r90027818d7ee242f60bcce7ae5b76bea"', ...self::signature('paper', $this->today('11:00')), 'guardianPersonId' => $guardian, 'signer' => 'guardian']]]);

        $this->post(self::PAGE.'/paperSignatures', ['documentId' => 'releasexxxxxxxxxxxxxxx', 'versions' => ['releasexxxxxxxxxxxxxxx' => '3'], 'signedOn' => $this->now->format('Y-m-d'), 'minor' => '1', 'nameAsSigned' => '',
            'guardianPersonId' => $guardian, 'guardianNameAsSigned' => 'Sample Guardian', 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect('http://localhost'.self::PAGE);

        $this->assertSame(['documentId' => 'releasexxxxxxxxxxxxxxx', 'versionNumber' => 3, 'signedOn' => $this->now->format('Y-m-d'), 'guardianNameAsSigned' => 'Sample Guardian', 'guardianPersonId' => $guardian],
            $this->api->callsTo('POST', self::PERSON.'/paperSignatures')[0]['body']);
    }

    public function test_a_refused_paper_signature_stays_on_the_form_in_the_servers_words_with_what_was_typed(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('POST', self::PERSON.'/paperSignatures', 400, A::refusal('malformed', 'Some of what you entered is not right.', ['nameAsSigned' => 'Type the name as it is written.']));

        $this->call('POST', self::PAGE.'/paperSignatures', ['documentId' => 'releasexxxxxxxxxxxxxxx', 'versions' => ['releasexxxxxxxxxxxxxxx' => '3'], 'signedOn' => $this->now->format('Y-m-d'), 'nameAsSigned' => '1', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::fromModal(self::PAGE))
            ->assertRedirect('http://localhost'.self::PAGE.'/paperSignatures/new');
        $this->api->answer('GET', self::PERSON, 200, self::newMember([self::agreement(false)]));

        $this->get(self::PAGE.'/paperSignatures/new')->assertOk()->assertSee('Type the name as it is written.')->assertSee('value="1"', false);
    }

    public function test_check_id_draws_the_legal_name_to_compare_and_sends_it_only_where_it_was_corrected(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 200, self::newMember());

        $form = $this->get(self::PAGE.'/identityChecks/new');
        self::assertPortalPage($form);
        $form->assertSeeInOrder(['Check ID', 'Legal name', 'value="Samuel Sample"', 'Check that the ID shows this name. Correct it if it does not. After you save, only an admin can change it.', 'Document type', 'Driving license'], false);

        $check = ['id' => A::id('check'), 'etag' => '"r328760fd25306d446c5f8f4b93899a08"', 'personId' => self::NEW_MEMBER, 'documentType' => 'passport', 'checkedBy' => ['id' => $this->personId, 'etag' => '"r8e2c1db5c643217697e36feb648b988a"', 'name' => 'Sample Member'], 'checkedAt' => $this->today('11:30')];
        $this->api->answer('POST', self::PERSON.'/identityChecks', 201, $check);
        $sent = ['documentType' => 'passport', 'legalName' => 'Samuel Q. Sample', 'drawn' => ['legalName' => 'Samuel Sample'], 'idempotencyKey' => str_repeat('c', 32)];
        $this->call('POST', self::PAGE.'/identityChecks', $sent, [], [], InPlace::fromModal(self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $this->api->answer('POST', self::PERSON.'/identityChecks', 201, $check);
        $this->post(self::PAGE.'/identityChecks', ['legalName' => 'Samuel Sample'] + $sent);

        $calls = $this->api->callsTo('POST', self::PERSON.'/identityChecks');
        $this->assertSame(['documentType' => 'passport', 'legalName' => 'Samuel Q. Sample'], $calls[0]['body']);
        $this->assertSame(['documentType' => 'passport'], $calls[1]['body'], 'A name as it was drawn is not sent.');
        $this->scriptPage(self::newMember(checks: [$check], fields: ['legalName' => 'Samuel Q. Sample', 'legalNameLocked' => true]));
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::HEAD_AND_STEPS))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowOnboardingPerson::HEAD_AND_STEPS);
        $this->assertStringContainsString('Legal name: Samuel Q. Sample', $parts[ShowOnboardingPerson::HEAD]);
        $this->assertStringContainsString('ID checked at 11:30 by Sample Member · Passport', $parts[ShowOnboardingPerson::STEPS]);
        $this->assertStringContainsString('data-mh-notice data-testid="done">ID check recorded.</div>', $html);
    }

    public function test_a_locked_legal_name_is_drawn_disabled_with_the_day_an_id_accepted_it(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $earlier = $this->now->modify('-3 days');
        $this->api->answer('GET', self::PERSON, 200, self::newMember(checks: [['id' => A::id('check'), 'etag' => '"r328760fd25306d446c5f8f4b93899a08"', 'personId' => self::NEW_MEMBER, 'documentType' => 'idCard', 'checkedBy' => ['id' => A::id('admin'), 'etag' => '"rb245feecb423200b8b7a58525fde8937"', 'name' => 'Sample Admin'], 'checkedAt' => $earlier->format('Y-m-d\TH:i:s\Z')]], fields: ['legalNameLocked' => true]));

        $this->get(self::PAGE.'/identityChecks/new')->assertOk()
            ->assertSee('value="Samuel Sample"  autocomplete="off"', false)
            ->assertSee('Checked against an ID on '.$earlier->format('F j, Y').'. An admin can change it.')
            ->assertSeeInOrder(['data-testid="legalName"', 'disabled'], false)
            ->assertDontSee('name="drawn[legalName]"', false);
    }

    public function test_the_photo_is_taken_with_the_camera_facing_away_sent_as_it_came_and_redraws_the_head_and_the_steps(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 200, self::newMember());

        $form = $this->get(self::PAGE.'/privatePhoto/edit');
        self::assertPortalPage($form);
        $form->assertSee('capture="environment"', false)->assertSee('enctype="multipart/form-data"', false)->assertSee('/assets/camera.js?v=', false);
        $form->assertSee('Tell the member before you take it: this is their private photo, not their public one. Only admins and their instructors see it.');

        $this->api->answer('PUT', self::PERSON.'/privatePhoto', 200, self::newMember());
        $this->call('POST', self::PAGE.'/privatePhoto', ['_method' => 'PUT', 'etag' => self::MEMBER_TAG], [], ['photo' => UploadedFile::fake()->createWithContent('photo.png', self::PICTURE)], InPlace::fromModal(self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);

        $this->assertSame(self::PICTURE, $this->api->callsTo('PUT', self::PERSON.'/privatePhoto')[0]['body']);
        $form->assertSee('<input type="hidden" name="etag" value="'.e(self::MEMBER_TAG).'">', false);
        $this->assertSame(self::MEMBER_TAG, $this->api->callsTo('PUT', self::PERSON.'/privatePhoto')[0]['headers']['If-Match'] ?? null, 'The photo goes with the tag of the person its form was drawn from.');
        $this->scriptPage(self::newMember(fields: ['privatePhoto' => ['takenAt' => $this->today('11:45'), 'takenBy' => ['id' => $this->personId, 'etag' => '"r8e2c1db5c643217697e36feb648b988a"', 'name' => 'Sample Member']]]));
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::HEAD_AND_STEPS))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowOnboardingPerson::HEAD_AND_STEPS);
        $this->assertStringContainsString('data-testid="onboardingPicture"', $parts[ShowOnboardingPerson::HEAD]);
        $this->assertStringContainsString('Photo taken at 11:45 by Sample Member', $parts[ShowOnboardingPerson::STEPS]);
        $this->assertStringContainsString('data-mh-notice data-testid="done">Photo saved.</div>', $html);
    }

    public function test_another_persons_record_the_server_does_not_give_is_a_page_in_its_words(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 404, A::refusal('notFound', 'There is no such person.'));

        $this->get(self::PAGE)->assertNotFound()->assertSee('There is no such person.');
    }
}
