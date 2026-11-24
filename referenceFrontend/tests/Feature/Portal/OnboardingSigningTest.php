<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Onboarding\ShowOnboardingPerson;
use App\Http\Middleware\AnswerModal;
use App\Services\Portal\OnboardingSignatureRequests;
use Carbon\CarbonImmutable;
use Psr\Log\LoggerInterface;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CalendarAnswers as C;
use Tests\Support\InPlace;
use Tests\Support\MemoryLogger;
use Tests\Support\RequirementAnswers as R;

/**
 * The steps of the agreements a person's onboarding requires, the code and the link (docs/design.md MEM-22, AGR-5,
 * AGR-6, CERT-15, ACC-30), with the client faked: each agreement required a step of its own, titled by it, and no
 * other agreement asked; Show code to sign for that agreement, and the code's panel it draws open,
 * with the steps reading themselves again only while it is shown; the panel signed and ended, and the reads stopped; New code and
 * Close; the row's line once a link is sent, to the address on record and to one typed; Email the link
 * and Record paper signature with the one agreement their step names, Email the link sent, and refused at its field; a refusal of the code in the row; and each
 * control drawn disabled without the permission. And the code's secret: drawn only as what the script draws
 * the QR code from, in no log line, and gone from the session after Close.
 */
final class OnboardingSigningTest extends PortalTestCase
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

    /** The secret the server gives with a code made. */
    private const string SECRET = 'Sg7Rt2Lp9Qz4Xv6Nb1Hc8Jd3Fs5Gm0Ya2Ue7Ko4Wi9';

    /** The secret of a second code. */
    private const string OTHER_SECRET = 'Sz3Mq8Lw1Pe6Rn4Vx9Kc2Hb7Jd5Fs0Ga3Yu8Oi1Ew6';

    /** Now: noon of today, where the organization is. */
    private CarbonImmutable $now;

    /** The frontend's log. */
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::now('UTC')->setTime(12, 0);
        $this->travelTo($this->now);
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_show_code_to_sign_makes_a_code_for_the_first_agreement_not_signed_and_the_panel_draws_it_open_with_the_steps_reading_again(): void
    {
        $this->scriptPage([]);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $steps = InPlace::part($html, ShowOnboardingPerson::STEPS);
        $this->assertMatchesRegularExpression('#<form method="post" action="http://localhost'.self::PAGE.'/signatureRequests" data-testid="stepAgreementAction" data-mh-target="'.ShowOnboardingPerson::CODE_AND_STEPS.'">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="delivery" value="code">\s*<input type="hidden" name="documentId" value="liabilityxxxxxxxxxxxxx">\s*<input type="hidden" name="idempotencyKey" value="[0-9a-f]{32}">\s*<button type="submit" class="btn btn-primary">Show code to sign</button>#', $steps);
        $this->assertSeeInOrderIn($steps, ['data-testid="stepAgreementMore"', '<span class="visually-hidden">More</span>',
            'href="http://localhost'.self::PAGE.'/signatureRequests/email?documentId=liabilityxxxxxxxxxxxxx" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::STEPS.'" data-testid="stepAgreementMore1">Email the link</a>',
            'href="http://localhost'.self::PAGE.'/paperSignatures/new?documentId=liabilityxxxxxxxxxxxxx" data-mh-modal="" data-mh-target="'.ShowOnboardingPerson::STEPS.'" data-testid="stepAgreementMore2">Record paper signature</a>']);
        $this->assertStringNotContainsString('data-mh-read-again', $html, 'Nothing is open, so nothing reads again.');
        $this->assertStringNotContainsString('data-testid="signingCodePanel"', InPlace::part($html, ShowOnboardingPerson::CODE), 'The code\'s part is empty.');

        $key = str_repeat('c', 32);
        $this->api->answer('POST', self::PERSON.'/signatureRequests', 201, $this->request('first', 'open', ['secret' => self::SECRET]));
        $this->call('POST', self::PAGE.'/signatureRequests', ['delivery' => 'code', 'documentId' => 'liabilityxxxxxxxxxxxxx', 'idempotencyKey' => $key], [], [], InPlace::pressed(ShowOnboardingPerson::CODE_AND_STEPS, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);

        $call = $this->api->callsTo('POST', self::PERSON.'/signatureRequests')[0];
        $this->assertSame(['documentId' => 'liabilityxxxxxxxxxxxxx', 'delivery' => 'code'], $call['body']);
        $this->assertSame($key, $call['headers']['Idempotency-Key'] ?? null);
        $this->scriptPage([$this->request('first', 'open')]);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::CODE_AND_STEPS))->assertOk()->getContent();
        $parts = InPlace::parts($html, ShowOnboardingPerson::CODE_AND_STEPS);
        $code = $parts[ShowOnboardingPerson::CODE];
        $this->assertStringContainsString('<span data-mh-walk-in-code="'.e('http://localhost/sign?request='.A::id('first').'&secret='.self::SECRET).'"></span>', $code);
        $this->assertMatchesRegularExpression('#\sid="signingCodePanel"[^>]*\sdata-mh-reveal#', $code);
        $this->assertSeeInOrderIn($code, ['<li>They scan this code with their phone.</li>', '<li>They read it and sign it there.</li>', '<li>For Sam only. The code lasts 10 minutes.</li>', 'New code', 'Close']);
        $this->assertMatchesRegularExpression('#id="signingNewCode" data-mh-target="'.ShowOnboardingPerson::CODE_AND_STEPS.'">\s*<input type="hidden" name="_token" value="[^"]+"[^>]*>\s*<input type="hidden" name="delivery" value="code">\s*<input type="hidden" name="idempotencyKey" value="[0-9a-f]{32}">\s*<input type="hidden" name="documentId" value="liabilityxxxxxxxxxxxxx">#', $code);
        $this->assertMatchesRegularExpression('#id="'.ShowOnboardingPerson::STEPS.'" data-mh-part=""\s+data-mh-read-again="'.ShowOnboardingPerson::READ_AGAIN_SECONDS.'" data-mh-target="'.ShowOnboardingPerson::CODE.'"#', $parts[ShowOnboardingPerson::STEPS]);
        $this->assertMatchesRegularExpression('#<script src="/assets/portal/walkIn\.js\?v=\d+" defer></script>#', $html);
        $this->assertSame(1, substr_count($html, self::SECRET), 'Drawn once, for the code alone.');
        $this->assertStringNotContainsString(self::SECRET, print_r($this->log->entries(), true));
    }

    public function test_the_panel_says_once_that_the_person_signed_or_that_the_code_ran_out_and_the_reads_stop(): void
    {
        $this->makeCode('first', self::SECRET);
        $this->scriptPage([$this->request('first', 'signed')], true);

        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::CODE))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Used:</span>\s*Sam signed the Release\.</p>#', InPlace::part($html, ShowOnboardingPerson::CODE));
        $this->assertStringContainsString('data-testid="stepAgreementMark"><svg', $html);
        $this->assertStringNotContainsString('data-mh-read-again', $html, 'The answer that shows the signature stops the reads.');
        $this->assertStringNotContainsString(self::SECRET, $html);

        $this->makeCode('second', self::OTHER_SECRET);
        $this->scriptPage([$this->request('second', 'ended')]);
        $html = (string) $this->get(self::PAGE)->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<span class="mh-code__word visually-hidden">Ended:</span>\s*The code ran out\. Sam hasn&\#039;t signed\.</p>#', $html);
        $this->assertStringNotContainsString('data-mh-read-again', $html);
        $this->assertNull(session(OnboardingSignatureRequests::SESSION));
    }

    public function test_new_code_makes_a_code_for_the_same_agreement_and_keeps_the_newer(): void
    {
        $this->makeCode('first', self::SECRET, 'rulesxxxxxxxxxxxxxxxxx');
        $this->api->answer('POST', self::PERSON.'/signatureRequests', 201, $this->request('second', 'open', ['secret' => self::OTHER_SECRET, 'agreement' => ['documentId' => 'rulesxxxxxxxxxxxxxxxxx', 'versionNumber' => 1, 'title' => 'House rules', 'body' => "You take part at your own risk.\n", 'bodyFormat' => 'plain', 'pdf' => null]]));

        $this->call('POST', self::PAGE.'/signatureRequests', ['delivery' => 'code', 'documentId' => 'rulesxxxxxxxxxxxxxxxxx', 'idempotencyKey' => str_repeat('e', 32)], [], [], InPlace::pressed(ShowOnboardingPerson::CODE_AND_STEPS, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);

        $this->assertSame(['documentId' => 'rulesxxxxxxxxxxxxxxxxx', 'delivery' => 'code'], $this->api->callsTo('POST', self::PERSON.'/signatureRequests')[1]['body']);
        $this->scriptPage([$this->request('second', 'open'), $this->request('first', 'ended')]);
        $code = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::CODE_AND_STEPS))->assertOk()->getContent(), ShowOnboardingPerson::CODE);
        $this->assertStringContainsString('secret='.self::OTHER_SECRET, $code);
        $this->assertStringContainsString('<input type="hidden" name="documentId" value="rulesxxxxxxxxxxxxxxxxx">', $code);
        $this->assertStringNotContainsString(self::SECRET, serialize(session(OnboardingSignatureRequests::SESSION)));
    }

    public function test_close_forgets_the_code_calling_nothing_and_the_part_is_empty(): void
    {
        $this->makeCode('first', self::SECRET);

        $calls = count($this->api->calls);
        $this->call('DELETE', self::PAGE.'/signingCode', [], [], [], InPlace::pressed(ShowOnboardingPerson::CODE_AND_STEPS, 'http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);

        $this->assertCount($calls, $this->api->calls, 'Close calls nothing.');
        $this->assertNull(session(OnboardingSignatureRequests::SESSION));
        $this->scriptPage([$this->request('first', 'open')]);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::CODE_AND_STEPS))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-testid="signingCodePanel"', InPlace::part($html, ShowOnboardingPerson::CODE));
        $this->assertStringNotContainsString('data-mh-read-again', $html, 'No code is shown, so nothing reads again, though the request is still open on the server.');
    }

    public function test_the_rows_line_says_where_the_newest_open_link_went_on_record_or_typed_and_a_link_alone_reads_nothing_again(): void
    {
        $this->scriptPage([
            $this->request('newest', 'open', ['delivery' => 'email', 'addressHint' => 's•••@e•••.org', 'createdAt' => $this->now->setTime(9, 58)->format(C::MOMENT)]),
            $this->request('older', 'ended', ['delivery' => 'email', 'addressHint' => 'o•••@e•••.org', 'createdAt' => $this->now->setTime(9, 40)->format(C::MOMENT)]),
        ]);
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="stepAgreementLine">Not signed yet. Link sent to s•••@e•••.org at 9:58 by Sample Admin.</span>', false)
            ->assertDontSee('data-mh-read-again', false);

        $this->scriptPage([$this->request('typed', 'open', ['etag' => '"r94145f3b28d563a86373b9f54607d907"', 'delivery' => 'email', 'addressHint' => 't•••@e•••.org', 'addressTyped' => true, 'createdAt' => $this->now->setTime(10, 5)->format(C::MOMENT)])]);
        $this->get(self::PAGE)->assertOk()->assertSee('data-testid="stepAgreementLine">Not signed yet. Link sent to another address at 10:05 by Sample Admin.</span>', false);
    }

    public function test_email_the_link_offers_its_agreement_and_the_address_on_record_and_sends_from_the_modal(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('GET', self::PERSON, 200, $this->newMember([]));
        $form = $this->get(self::PAGE.'/signatureRequests/email?documentId=rulesxxxxxxxxxxxxxxxxx');
        self::assertPortalPage($form);
        $form->assertSeeInOrder(['Email the link', 'It goes to the email address on their record.', '<input type="hidden" name="documentId" value="rulesxxxxxxxxxxxxxxxxx">', 'Or another email address', 'Send'], false);

        $this->api->forgetAnswers();
        $this->api->answer('GET', self::PERSON, 200, $this->newMember([], ['email' => null], [$this->agreement(false)]));
        $this->get(self::PAGE.'/signatureRequests/email?documentId=liabilityxxxxxxxxxxxxx')->assertOk()->assertSee('<input type="hidden" name="documentId" value="liabilityxxxxxxxxxxxxx">', false)
            ->assertSee('Email address')->assertDontSee('Or another email address')->assertDontSee('It goes to the email address on their record.')->assertDontSee('data-testid="emailLinkAgreement"', false);

        $this->api->answer('POST', self::PERSON.'/signatureRequests', 201, $this->request('mail', 'open', ['delivery' => 'email', 'addressHint' => 's•••@e•••.org']));
        $this->call('POST', self::PAGE.'/signatureRequests', ['delivery' => 'email', 'documentId' => 'rulesxxxxxxxxxxxxxxxxx', 'email' => '', 'idempotencyKey' => str_repeat('d', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost'.self::PAGE);
        $this->api->forgetAnswers();
        $this->api->answer('POST', self::PERSON.'/signatureRequests', 201, $this->request('typed', 'open', ['delivery' => 'email', 'addressTyped' => true]));
        $this->call('POST', self::PAGE.'/signatureRequests', ['delivery' => 'email', 'documentId' => 'liabilityxxxxxxxxxxxxx', 'email' => 'other@example.org', 'idempotencyKey' => str_repeat('f', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertNoContent();

        $calls = $this->api->callsTo('POST', self::PERSON.'/signatureRequests');
        $this->assertSame(['documentId' => 'rulesxxxxxxxxxxxxxxxxx', 'delivery' => 'email'], $calls[0]['body'], 'The address on record is not sent.');
        $this->assertSame(str_repeat('d', 32), $calls[0]['headers']['Idempotency-Key'] ?? null);
        $this->assertSame(['documentId' => 'liabilityxxxxxxxxxxxxx', 'delivery' => 'email', 'email' => 'other@example.org'], $calls[1]['body']);
        $this->scriptPage([$this->request('typed', 'open', ['delivery' => 'email', 'addressTyped' => true])]);
        $html = (string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::STEPS))->assertOk()->getContent();
        $this->assertStringContainsString('Link sent to another address at 12:00 by Sample Admin.', InPlace::part($html, ShowOnboardingPerson::STEPS));
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.OnboardingSignatureRequests::SENT.'</div>', $html);
    }

    public function test_a_refused_email_stays_in_the_modal_at_its_field_with_what_was_typed(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('POST', self::PERSON.'/signatureRequests', 400, A::refusal('malformed', 'Some of what you entered is not right.', ['email' => 'Type an email address.']));

        $this->call('POST', self::PAGE.'/signatureRequests', ['delivery' => 'email', 'documentId' => 'liabilityxxxxxxxxxxxxx', 'email' => 'not-an-address', 'idempotencyKey' => str_repeat('a', 32)], [], [], InPlace::fromModal('http://localhost'.self::PAGE))
            ->assertRedirect('http://localhost'.self::PAGE.'/signatureRequests/email');
        $this->api->answer('GET', self::PERSON, 200, $this->newMember([]));

        $this->get(self::PAGE.'/signatureRequests/email')->assertOk()->assertSee('Type an email address.')->assertSee('value="not-an-address"', false)
            ->assertDontSee('data-mh-modal-refusal', false);
    }

    public function test_a_refused_code_is_drawn_in_the_row_in_the_servers_words(): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $words = 'Say whether Sam is 18 or older, or under 18, first.';
        $this->api->answer('POST', self::PERSON.'/signatureRequests', 422, A::refusal('ageNeeded', $words));

        $this->call('POST', self::PAGE.'/signatureRequests', ['delivery' => 'code', 'documentId' => 'liabilityxxxxxxxxxxxxx', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::pressed(ShowOnboardingPerson::CODE_AND_STEPS, 'http://localhost'.self::PAGE))
            ->assertRedirect('http://localhost'.self::PAGE);
        $this->scriptPage([], fields: ['dateOfBirth' => null, 'statedAge' => null, 'under18' => null]);

        $steps = InPlace::part((string) $this->get(self::PAGE, InPlace::read(ShowOnboardingPerson::CODE_AND_STEPS))->assertOk()->getContent(), ShowOnboardingPerson::STEPS);
        $this->assertStringContainsString('data-testid="stepAgreementRefusal">', $steps);
        $this->assertStringContainsString($words, $steps);
        $this->assertStringContainsString('data-testid="stepAgreementAgeAdult"', $steps, 'The answers are offered after the refusal.');
        $this->assertStringContainsString('data-testid="stepAgreementAgeUnder18"', $steps);
        $this->assertSame([], session(OnboardingSignatureRequests::SESSION) ?? [], 'No code is kept.');
    }

    public function test_each_agreement_required_is_a_step_of_its_own_and_an_agreement_nothing_requires_is_not_asked(): void
    {
        $this->scriptPage([], agreements: [$this->agreement(false), $this->houseRules(false), $this->machineRelease(false)], required: ['liabilityxxxxxxxxxxxxx', 'rulesxxxxxxxxxxxxxxxxx']);

        $steps = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertSeeInOrderIn($steps, ['id="stepAgreementliabilityxxxxxxxxxxxxx"', '<span class="mh-onboarding__name">Release</span>', 'Not signed yet.', 'name="documentId" value="liabilityxxxxxxxxxxxxx"',
            'id="stepAgreementrulesxxxxxxxxxxxxxxxxx"', '<span class="mh-onboarding__name">House rules</span>', 'Not signed yet.', 'name="documentId" value="rulesxxxxxxxxxxxxxxxxx"',
            'paperSignatures/new?documentId=rulesxxxxxxxxxxxxxxxxx']);
        $this->assertStringNotContainsString('Machine release', $steps);
        $this->assertStringNotContainsString('releasexxxxxxxxxxxxxxx', $steps);

        $this->scriptPage([], agreements: [$this->agreement(true), $this->houseRules(false), $this->machineRelease(false)], required: ['liabilityxxxxxxxxxxxxx', 'rulesxxxxxxxxxxxxxxxxx']);
        $some = InPlace::part((string) $this->get(self::PAGE)->assertOk()->getContent(), ShowOnboardingPerson::STEPS);

        $this->assertMatchesRegularExpression('#id="stepAgreementliabilityxxxxxxxxxxxxx" data-testid="stepAgreement">\s*<span class="mh-onboarding__mark mh-onboarding__mark--done"#', $some);
        $this->assertStringContainsString('Signed at 12:00, on their phone.', $some);
        $this->assertStringNotContainsString('name="documentId" value="liabilityxxxxxxxxxxxxx"', $some, 'A signed agreement offers nothing to sign.');
        $this->assertStringContainsString('name="documentId" value="rulesxxxxxxxxxxxxxxxxx"', $some);
    }

    public function test_the_forms_offer_the_agreement_their_step_names_and_none_once_it_is_signed(): void
    {
        $this->scriptPage([], agreements: [$this->agreement(false), $this->houseRules(false), $this->machineRelease(false)]);

        $email = (string) $this->get(self::PAGE.'/signatureRequests/email?documentId=rulesxxxxxxxxxxxxxxxxx')->assertOk()->getContent();
        $paper = (string) $this->get(self::PAGE.'/paperSignatures/new?documentId=rulesxxxxxxxxxxxxxxxxx')->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="documentId" value="rulesxxxxxxxxxxxxxxxxx">', $email, 'The one agreement is offered, so there is no choice.');
        $this->assertStringContainsString('value="rulesxxxxxxxxxxxxxxxxx"', $paper);
        foreach ([$email, $paper] as $form) {
            $this->assertStringNotContainsString('liabilityxxxxxxxxxxxxx', $form);
            $this->assertStringNotContainsString('releasexxxxxxxxxxxxxxx', $form);
        }

        $this->scriptPage([], agreements: [$this->agreement(true)]);
        $this->assertStringNotContainsString('name="documentId"', (string) $this->get(self::PAGE.'/signatureRequests/email?documentId=liabilityxxxxxxxxxxxxx')->assertOk()->getContent(), 'Nothing is left to sign of it.');
    }

    public function test_show_code_to_sign_and_more_are_drawn_disabled_without_the_permission(): void
    {
        $this->scriptPage([], permissions: ['members.person.identify', 'members.personList.view', 'members.person.view', 'members.personPhoto.view', 'members.privatePhoto.view', 'members.agreementSignature.view', 'members.identityCheck.view', 'members.identityCheck.create', 'certifications.certificationHolding.view']);

        $page = $this->get(self::PAGE)->assertOk();

        self::assertControlDisabled($page, 'stepAgreementAction');
        $page->assertSee('data-testid="stepAgreementMore"', false);
        self::assertControlDisabled($page, 'stepAgreementMore1');
        self::assertControlDisabled($page, 'stepAgreementMore2');
    }

    /**
     * Make a code as Show code to sign does, so the browser keeps its secret.
     *
     * @param  string  $word  The request's word.
     * @param  string  $secret  Its secret.
     * @param  string  $documentId  The agreement it asks.
     */
    private function makeCode(string $word, string $secret, string $documentId = 'liabilityxxxxxxxxxxxxx'): void
    {
        $this->signInAsMember(permissions: self::ONBOARDS);
        $this->api->answer('POST', self::PERSON.'/signatureRequests', 201, $this->request($word, 'open', ['secret' => $secret, 'agreement' => ['documentId' => $documentId, 'versionNumber' => 1, 'title' => 'Release', 'body' => "You take part at your own risk.\n", 'bodyFormat' => 'plain', 'pdf' => null]]));
        $this->post(self::PAGE.'/signatureRequests', ['delivery' => 'code', 'documentId' => $documentId, 'idempotencyKey' => bin2hex(random_bytes(16))])->assertStatus(303);
        $this->api->forgetAnswers();
    }

    /**
     * Script the page's reads, for a person who onboards signed in.
     *
     * @param  list<array<string, mixed>>  $requests  The person's signature requests, newest first.
     * @param  bool  $signed  Whether the person has signed every agreement.
     * @param  list<string>  $permissions  What the person who onboards holds.
     * @param  array<string, mixed>  $fields  Fields of the person in place of the defaults.
     * @param  ?list<array<string, mixed>>  $agreements  Where they stand in each agreement; null for those `$signed` says.
     * @param  list<string>  $required  The documents of the agreements the orientation requires, in order; each is met where the person is current in it.
     */
    private function scriptPage(array $requests, bool $signed = false, array $permissions = self::ONBOARDS, array $fields = [], ?array $agreements = null, array $required = ['liabilityxxxxxxxxxxxxx']): void
    {
        $this->api->forgetAnswers();
        $this->signInAsMember(permissions: $permissions);
        $person = $this->newMember($requests, $fields, $agreements ?? ($signed ? [$this->agreement(true)] : null));
        $this->api->fallback('GET', self::PERSON, 200, $person);
        $this->api->answer('GET', '/api/v1/certifications', 200, A::list([R::orientation()]));
        $items = [];
        foreach ($required as $documentId) {
            foreach ($person['included']['agreements']['items'] as $agreement) {
                if ($agreement['documentId'] === $documentId) {
                    $items[] = R::agreement($documentId, $agreement['title'], $agreement['current']);
                }
            }
        }
        $this->api->fallback('GET', self::PERSON.'/requirements', 200, R::list(self::NEW_MEMBER, $items));
        $this->api->fallback('GET', self::PERSON.'/photo', 404, A::refusal('notFound', 'There is no such photo.'));
    }

    /**
     * The person as the onboarding page reads them: two agreements not signed, the agreement first and then
     * the course's, unless others are given, and their signature requests.
     *
     * @param  list<array<string, mixed>>  $requests  Their signature requests, newest first.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @param  ?list<array<string, mixed>>  $agreements  Where they stand in each agreement; null for the two not signed.
     * @return array<string, mixed>
     */
    private function newMember(array $requests, array $fields = [], ?array $agreements = null): array
    {
        return self::personAnswer(self::NEW_MEMBER, [
            'displayName' => 'Sam', 'legalName' => 'Samuel Sample', 'email' => 'sam@example.org', 'legalNameLocked' => false, 'privatePhoto' => null,
            'standing' => 'good', 'guardians' => [],
            'included' => [
                'agreements' => A::list($agreements ?? [$this->agreement(false), $this->houseRules(false)]),
                'identityChecks' => A::list([]), 'certificationHoldings' => A::list([]), 'signatureRequests' => A::list($requests),
            ],
            'includable' => ['agreements', 'identityChecks', 'certificationHoldings', 'signatureRequests'],
            'includeWaiting' => [],
            ...$fields,
        ]);
    }

    /**
     * Where the person stands in an agreement titled Agreement.
     *
     * @param  bool  $current  Whether they are current in it.
     * @return array<string, mixed>
     */
    private function agreement(bool $current): array
    {
        $signatures = $current ? [['id' => A::id('signature'), 'etag' => '"r5ad0b6768f6d63af4cfcfe5673a4d04c"', 'personId' => self::NEW_MEMBER, 'documentId' => 'liabilityxxxxxxxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person',
            'place' => 'onboarding', 'credentialType' => null, 'nameAsSigned' => 'Samuel Sample', 'signedAt' => $this->now->format(C::MOMENT), 'voided' => false, 'hasScan' => false, 'counts' => true]] : [];

        return ['etag' => '"rc9304aa5bd67e5e9182b4a852970e285"', 'personId' => self::NEW_MEMBER, 'documentId' => 'liabilityxxxxxxxxxxxxx', 'title' => 'Release', 'currentVersionNumber' => 3, 'current' => $current, 'stillToSign' => $current ? [] : ['person'], 'signers' => ['person'], 'signAgainBy' => null, 'signatures' => $signatures];
    }

    /**
     * Where the person stands in a second agreement, House rules.
     *
     * @param  bool  $current  Whether they are current in it.
     * @return array<string, mixed>
     */
    private function houseRules(bool $current): array
    {
        return ['etag' => '"r5f47d5bb263c2c381419f3f123ee228b"', 'documentId' => 'rulesxxxxxxxxxxxxxxxxx', 'title' => 'House rules', 'signatures' => []] + $this->agreement($current);
    }

    /**
     * Where the person stands in an agreement nothing requires.
     *
     * @param  bool  $current  Whether they are current in it.
     * @return array<string, mixed>
     */
    private function machineRelease(bool $current): array
    {
        return ['etag' => '"r221623051573990ca496261ddef31e43"', 'documentId' => 'releasexxxxxxxxxxxxxxx', 'title' => 'Machine release', 'signatures' => []] + $this->agreement($current);
    }

    /**
     * A signature request made for the person.
     *
     * @param  string  $word  The request's word.
     * @param  string  $status  Where it stands.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    private function request(string $word, string $status, array $fields = []): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r5d6d6ddbc933cf4c836af506e862ab4d"', 'status' => $status, 'expiresAt' => $this->now->addMinutes(10)->format(C::MOMENT),
            'agreement' => ['documentId' => 'liabilityxxxxxxxxxxxxx', 'versionNumber' => 3, 'title' => 'Release', 'body' => "You take part at your own risk.\n", 'bodyFormat' => 'plain', 'pdf' => null], 'place' => null, 'forName' => 'Sam', 'stillToSign' => ['person'], 'signers' => ['person'],
            'event' => null, 'eventCheckInId' => null, 'delivery' => 'code', 'createdBy' => ['id' => A::id('admin'), 'etag' => '"r79df3df3f547f6d960bf771ee068dee1"', 'name' => 'Sample Admin'],
            'createdAt' => $this->now->format(C::MOMENT), 'addressHint' => null, 'addressTyped' => false, 'signedAt' => null, ...$fields,
        ];
    }

    /**
     * Assert that the markup holds each text, in order, as it is written.
     *
     * @param  string  $html  The page or part.
     * @param  list<string>  $texts  The texts.
     */
    private function assertSeeInOrderIn(string $html, array $texts): void
    {
        $at = 0;
        foreach ($texts as $text) {
            $found = strpos($html, $text, $at);
            $this->assertNotFalse($found, 'The markup holds '.$text.' after what came before.');
            $at = (int) $found + strlen($text);
        }
    }
}
