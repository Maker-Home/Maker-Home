<?php

declare(strict_types=1);

namespace Tests\Feature\Signing;

use App\Http\Controllers\Public\Signing\ShowSignatureRequest;
use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Http\Controllers\Public\Signing\SignSignatureRequest;
use Tests\Support\Admin\ContractAnswers as A;

/**
 * The phone's page of a person under 18 (docs/design.md AGR-8), whose agreement takes two parts, their
 * own and a parent or guardian's, through the one request, with the client's answers scripted and script
 * off: the line under the title, the text once and a form for each part still to sign, in order, each
 * with its own heading, label, key and signer; the line after one part, with the other's form alone; the
 * line after both; and each refusal drawn beside the form it answered.
 */
final class MinorSigningPageTest extends SigningTestCase
{
    /** The request's address of signatures. */
    private string $signatures;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->signatures = '/api/v1/signatureRequests/'.$this->requestId.'/agreementSignatures';
    }

    public function test_with_both_parts_to_sign_the_page_draws_the_line_the_text_once_and_the_two_forms_in_order(): void
    {
        $this->holdCode();
        $this->scriptMinor(['person', 'guardian']);
        $this->scriptText();

        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $page->assertSeeInOrder(['Sample waiver', 'For Sample Child · Sample class', ShowSignatureRequest::minorLine('Sample Child'), 'First paragraph of the waiver.',
            'Sample Child signs', ShowSignatureRequest::AGREE, ShowSignatureRequest::NAME_LABEL, '>Sign</button>',
            ShowSignatureRequest::GUARDIAN_SIGNS, ShowSignatureRequest::AGREE, ShowSignatureRequest::GUARDIAN_NAME_LABEL, '>Sign</button>'], false);
        $this->assertSame('For Sample Child. Sample Child signs, and a parent or guardian signs.', ShowSignatureRequest::minorLine('Sample Child'));
        $this->assertSame(1, substr_count($page->getContent() ?: '', 'First paragraph of the waiver.'));
        $person = self::formOf($page->getContent() ?: '', 'person');
        $guardian = self::formOf($page->getContent() ?: '', 'guardian');
        $this->assertStringContainsString('name="signer" value="person"', $person);
        $this->assertStringContainsString('name="signer" value="guardian"', $guardian);
        $this->assertNotSame(self::keyOf($person), self::keyOf($guardian), 'Each form carries its own key.');
        $this->assertStringContainsString('data-mh-target="'.ShowSignatureRequest::PART.'"', $person);
    }

    public function test_where_one_part_is_signed_only_the_other_form_is_drawn(): void
    {
        $this->holdCode();
        $this->scriptMinor(['guardian']);
        $this->scriptText();

        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $page->assertSee(ShowSignatureRequest::minorLine('Sample Child'))->assertSee(ShowSignatureRequest::personSignedLine('Sample Child'))
            ->assertSee(ShowSignatureRequest::GUARDIAN_SIGNS)->assertDontSee('Sample Child signs</h2>', false);
        $this->assertSame(1, substr_count($page->getContent() ?: '', 'data-testid="signingForm"'));
    }

    public function test_a_fresh_load_after_the_guardian_signed_first_draws_the_minors_own_form_and_says_the_guardian_signed(): void
    {
        $this->holdCode();
        $this->scriptMinor(['person']);
        $this->scriptText();

        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $page->assertSeeInOrder([ShowSignatureRequest::minorLine('Sample Child'), ShowSignatureRequest::guardianSignedLine(), 'Sample Child signs</h2>', ShowSignatureRequest::NAME_LABEL], false)
            ->assertDontSee(ShowSignatureRequest::GUARDIAN_NAME_LABEL);
        $this->assertSame('✓ A parent or guardian signed.', ShowSignatureRequest::guardianSignedLine());
        $this->assertSame(1, substr_count($page->getContent() ?: '', 'data-testid="signingForm"'));
    }

    public function test_with_both_parts_signed_the_page_says_it_is_signed_and_draws_no_form(): void
    {
        $this->holdCode();
        $this->scriptMinor([], 'signed');

        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee(ShowSignatureRequest::SIGNED_ALREADY)->assertDontSee('>Sign</button>', false);
    }

    public function test_the_persons_own_part_sends_its_signer_and_the_page_says_who_signs_now_keeping_the_code(): void
    {
        $this->holdCode();
        $this->api->answer('POST', $this->signatures, 200, $this->minor(['guardian']));
        $this->scriptMinor(['guardian']);
        $this->scriptText();

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'person', 'nameAsSigned' => 'Sample Child']))->assertStatus(303)->assertRedirect('/sign/'.$this->requestId);
        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $body = $this->api->callsTo('POST', $this->signatures)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame('person', $body['signer'] ?? null);
        $page->assertSeeInOrder([SignSignatureRequest::personSigned('Sample Child'), ShowSignatureRequest::GUARDIAN_SIGNS])->assertDontSee('Sample Child signs</h2>', false);
        $this->assertSame('✓ Sample Child signed. Now a parent or guardian signs.', SignSignatureRequest::personSigned('Sample Child'));
        $this->assertSame(self::SECRET, session(SigningCodes::SESSION)[$this->requestId]['secret'] ?? null, 'The code is kept for the other part.');
    }

    public function test_the_guardians_part_sends_its_signer_and_the_page_then_draws_the_persons_own_part_as_a_minors(): void
    {
        $this->holdCode();
        $this->api->answer('POST', $this->signatures, 200, $this->minor(['person']));
        $this->scriptMinor(['person']);
        $this->scriptText();

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'guardian', 'nameAsSigned' => 'Jane Sample']))->assertStatus(303);
        $page = $this->get('/sign/'.$this->requestId)->assertOk();

        $body = $this->api->callsTo('POST', $this->signatures)[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame('guardian', $body['signer'] ?? null);
        $page->assertSeeInOrder([SignSignatureRequest::guardianSigned('Sample Child'), ShowSignatureRequest::minorLine('Sample Child'), 'Sample Child signs', ShowSignatureRequest::NAME_LABEL])
            ->assertDontSee(ShowSignatureRequest::GUARDIAN_NAME_LABEL);
        $this->assertSame('✓ A parent or guardian signed. Now Sample Child signs.', SignSignatureRequest::guardianSigned('Sample Child'));
    }

    public function test_after_both_parts_the_page_says_it_is_signed_and_forgets_the_code(): void
    {
        $this->holdCode();
        $this->api->answer('POST', $this->signatures, 200, $this->minor([], 'signed'));

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'person']))->assertStatus(303);

        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee(SignSignatureRequest::DONE)->assertDontSee('>Sign</button>', false);
        $this->assertSame([], session(SigningCodes::SESSION));
    }

    public function test_a_refusal_is_drawn_inside_the_form_it_answered(): void
    {
        $this->holdCode();
        $this->api->answer('POST', $this->signatures, 409, A::refusal('alreadySigned', 'A parent or guardian has signed this already.'));
        $this->api->answer('POST', $this->signatures, 422, A::refusal('signerNeeded', 'Say who is signing: Sample Child or a parent or guardian.'));
        $this->scriptMinor(['person', 'guardian']);
        $this->scriptText();

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'guardian']))->assertStatus(303);
        $guardianRefused = $this->get('/sign/'.$this->requestId)->assertOk()->getContent() ?: '';
        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'person']))->assertStatus(303);
        $personRefused = $this->get('/sign/'.$this->requestId)->assertOk()->getContent() ?: '';

        $this->assertStringContainsString('A parent or guardian has signed this already.', self::formOf($guardianRefused, 'guardian'));
        $this->assertStringNotContainsString('has signed this already', self::formOf($guardianRefused, 'person'));
        $this->assertStringContainsString('Say who is signing', self::formOf($personRefused, 'person'));
        $this->assertStringNotContainsString('data-testid="signingRefused"', $personRefused);
    }

    public function test_the_guardians_part_without_a_name_or_the_box_says_so_in_its_own_form_with_the_name_typed_put_back(): void
    {
        $this->holdCode();
        $this->scriptMinor(['person', 'guardian']);
        $this->scriptText();

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'guardian', 'nameAsSigned' => '  ']))->assertStatus(303);
        $page = $this->get('/sign/'.$this->requestId)->assertOk()->getContent() ?: '';
        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'guardian', 'agreed' => '', 'nameAsSigned' => 'Jane Sample']))->assertStatus(303);
        $unticked = $this->get('/sign/'.$this->requestId)->assertOk()->getContent() ?: '';

        $this->assertStringContainsString(SignSignatureRequest::NO_NAME, self::formOf($page, 'guardian'));
        $this->assertStringNotContainsString(SignSignatureRequest::NO_NAME, self::formOf($page, 'person'));
        $this->assertStringContainsString(SignSignatureRequest::NOT_TICKED, self::formOf($unticked, 'guardian'));
        $this->assertStringContainsString('value="Jane Sample"', self::formOf($unticked, 'guardian'));
        $this->assertStringNotContainsString('value="Jane Sample"', self::formOf($unticked, 'person'));
        $this->assertSame([], $this->api->callsTo('POST', $this->signatures));
    }

    public function test_with_only_the_guardians_part_left_its_missing_name_is_said_in_its_form(): void
    {
        $this->holdCode();
        $this->scriptMinor(['guardian']);
        $this->scriptText();

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'guardian', 'nameAsSigned' => '']))->assertStatus(303);

        $this->assertStringContainsString(SignSignatureRequest::NO_NAME, self::formOf($this->get('/sign/'.$this->requestId)->assertOk()->getContent() ?: '', 'guardian'));
    }

    public function test_an_open_request_with_nothing_left_to_sign_says_it_is_signed_and_draws_no_form(): void
    {
        $this->holdCode();
        $this->scriptMinor([]);

        $this->get('/sign/'.$this->requestId)->assertOk()->assertSee(ShowSignatureRequest::SIGNED_ALREADY)->assertDontSee('>Sign</button>', false);
    }

    public function test_a_refusal_of_a_part_no_longer_drawn_is_said_at_the_top(): void
    {
        $this->holdCode();
        $this->api->answer('POST', $this->signatures, 409, A::refusal('alreadySigned', 'A parent or guardian has signed this already.'));
        $this->scriptMinor(['person']);
        $this->scriptText();

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'guardian']))->assertStatus(303);
        $this->get('/sign/'.$this->requestId)->assertOk()->assertSeeInOrder(['data-testid="signingRefused"', 'A parent or guardian has signed this already.', 'Sample Child signs'], false);
    }

    public function test_after_an_answer_whose_outcome_is_unknown_the_form_sends_the_same_key_again_and_the_other_a_new_one(): void
    {
        $this->holdCode();
        $this->api->answer('POST', $this->signatures, 503, A::refusal('unavailable', 'The service is unavailable. Try again shortly.'));
        $this->scriptMinor(['person', 'guardian']);
        $this->scriptText();

        $this->post('/sign/'.$this->requestId.'/signature', self::press(['signer' => 'guardian', 'idempotencyKey' => str_repeat('d', 32)]))->assertStatus(303);
        $page = $this->get('/sign/'.$this->requestId)->assertOk()->getContent() ?: '';

        $this->assertSame(str_repeat('d', 32), self::keyOf(self::formOf($page, 'guardian')));
        $this->assertNotSame(str_repeat('d', 32), self::keyOf(self::formOf($page, 'person')));
    }

    /**
     * A minor's request, as its read or a signature answers it.
     *
     * @param  list<string>  $stillToSign  The parts still to sign.
     * @param  string  $status  How it stands.
     * @return array<string, mixed>
     */
    private function minor(array $stillToSign, string $status = 'open'): array
    {
        return $this->request($status, fields: ['forName' => 'Sample Child', 'stillToSign' => $stillToSign, 'signers' => ['person', 'guardian']]);
    }

    /**
     * Script a minor's request's read, for every call.
     *
     * @param  list<string>  $stillToSign  The parts still to sign.
     * @param  string  $status  How it stands.
     */
    private function scriptMinor(array $stillToSign, string $status = 'open'): void
    {
        $this->api->fallback('GET', '/api/v1/signatureRequests/'.$this->requestId, 200, $this->minor($stillToSign, $status));
    }

    /**
     * The form of one part, as the page draws it.
     *
     * @param  string  $html  The page.
     * @param  string  $signer  Whose part.
     */
    private static function formOf(string $html, string $signer): string
    {
        preg_match('/<form\b[^>]*data-signer="'.$signer.'".*?<\/form>/s', $html, $match);

        return $match[0] ?? '';
    }

    /**
     * The idempotency key a form carries.
     *
     * @param  string  $form  The form.
     */
    private static function keyOf(string $form): string
    {
        preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', $form, $match);

        return $match[1] ?? '';
    }
}
