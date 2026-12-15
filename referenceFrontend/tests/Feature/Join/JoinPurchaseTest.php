<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Http\Controllers\Public\Join\JoinSteps;
use App\Http\Controllers\Public\Join\ShowJoining;
use App\Services\Admin\AdminFeedback;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\CheckoutWords;
use App\Services\Checkout\KeptCheckout;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Portal\AgreementTick;
use Illuminate\Contracts\Session\Session;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CheckoutWayBack;
use Tests\Support\RefundStates;
use Tests\Support\VersionPdfs;

/**
 * The pages of one joining (docs/design.md MEM-4, MEM-5, D243), with the client faked: each agreement on
 * a page of its own, signed by a box ticked and a full name typed, on the purchase for a visitor and on their record for a
 * person signed in; the purchase's page in each state it can stand in; the press that hands over to the
 * checkout page and the one that finishes where nothing is to pay; and a joining another browser
 * started, which is not reached.
 */
final class JoinPurchaseTest extends JoinTestCase
{
    /** The address of the agreement's page in the joining. */
    private function agreementPath(): string
    {
        return $this->purchasePath().'/agreements/liabilityWaiverxxxxxxx/versions/3';
    }

    public function test_an_agreements_page_draws_the_whole_text_a_required_tick_and_the_full_name_to_type(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(), self::asked('codeOfConductxxxxxxxxx', false, 'Code of conduct')]));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, self::agreementText());

        $page = $this->get($this->agreementPath());

        $page->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $html = (string) $page->getContent();
        $this->assertInOrder($html, ['href="'.$this->purchasePath().'"', 'Back to joining', 'Liability waiver', 'Agreement 1 of 2', 'Read it through',
            'You take part at your own &lt;b&gt;risk&lt;/b&gt;.</p>', 'Sign it at the foot.</p>',
            'action="'.$this->agreementPath().'/signature"', 'type="checkbox"', 'name="agreed" value="1"', 'data-testid="agreementTick" required', 'I have read this and I agree.', 'Full name', 'name="nameAsSigned"', '>Sign</button>']);
        $this->assertPlainPage($html);
        $this->assertStringNotContainsString('Your name, as you sign it', $html);
        $this->assertSame(self::PURCHASE_SECRET, $this->api->callsTo('GET', $this->purchaseApi())[0]['query']['secret'] ?? null, 'The purchase is read with the session\'s secret.');
        $this->assertStringNotContainsString(self::PURCHASE_SECRET, $html, 'The browser never holds the secret.');
    }

    public function test_an_agreements_page_draws_its_version_as_typed_reading_no_mark_or_with_the_marks(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked()]));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, "# not a heading\n- not a list\n*not emphasis*"));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, "# A heading\n- An item\n*emphasis*", 'marks'));

        $plain = (string) $this->get($this->agreementPath())->assertOk()->getContent();
        $marks = (string) $this->get($this->agreementPath())->assertOk()->getContent();

        $this->assertInOrder($plain, ['<p class=""># not a heading</p>', '<p class="">- not a list</p>', '<p class="mb-0">*not emphasis*</p>']);
        $this->assertStringNotContainsString('<em>', $plain, 'A version kept as typed reads no mark.');
        $this->assertInOrder($marks, ['<h3 class="mt-3">A heading</h3>', '<li>An item</li>', '<em>emphasis</em>']);
    }

    public function test_an_agreements_page_of_a_version_given_as_a_pdf_draws_its_title_size_and_link_above_the_form(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked()]));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, A::agreementVersion('liabilityWaiver', 3, '', 'pdf', [...VersionPdfs::fields(), 'title' => 'Pelican release']));

        $html = (string) $this->get($this->agreementPath())->assertOk()->getContent();

        VersionPdfs::assertDrawn($html, A::id('liabilityWaiver'), 3, 'Pelican release');
        $this->assertInOrder($html, ['data-testid="openVersionPdf"', 'I have read this and I agree.', '>Sign</button>']);
    }

    public function test_an_agreement_signed_already_goes_on_and_one_not_asked_is_not_found(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));

        $this->get($this->agreementPath())->assertStatus(303)->assertRedirect($this->purchasePath());
        $this->get($this->purchasePath().'/agreements/codeOfConductxxxxxxxxx/versions/3')->assertNotFound();
    }

    public function test_an_agreements_version_the_server_refuses_or_does_not_have_is_not_found(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked()]));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 403, A::refusal('permissionMissing', 'You can\'t do that, or it doesn\'t exist.', [], 'content.document.view'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked()]));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 404, A::refusal('notFound', 'There is no such version.'));

        $this->get($this->agreementPath())->assertNotFound()->assertDontSee('You can&#039;t do that', false);
        $this->get($this->agreementPath())->assertNotFound();
    }

    public function test_a_visitor_signs_on_the_purchase_once_and_goes_on_to_pay(): void
    {
        $this->keepPurchase();
        $this->api->respond('POST', $this->purchaseApi().'/agreementSignatures', 200, $this->purchase('open', [self::asked(signed: true)]));
        $key = str_repeat('ef', 16);

        $this->post($this->agreementPath().'/signature', ['idempotencyKey' => $key, AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Visitor'])
            ->assertStatus(303)->assertRedirect($this->purchasePath())->assertSessionHas('admin.done', JoinSteps::SIGNED);

        $call = $this->api->callsTo('POST', $this->purchaseApi().'/agreementSignatures')[0];
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'nameAsSigned' => 'Sample Visitor'], $call['body']);
        $this->assertSame($key, $call['headers']['Idempotency-Key'] ?? null);
    }

    public function test_after_one_agreement_the_next_still_to_sign_is_opened(): void
    {
        $this->keepPurchase();
        $this->api->respond('POST', $this->purchaseApi().'/agreementSignatures', 200, $this->purchase('open', [self::asked(signed: true), self::asked('codeOfConductxxxxxxxxx', false, 'Code of conduct')]));

        $this->post($this->agreementPath().'/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Visitor'])
            ->assertRedirect($this->purchasePath().'/agreements/codeOfConductxxxxxxxxx/versions/3');
    }

    public function test_a_person_signed_in_signs_on_their_own_record(): void
    {
        $this->signInAsMember();
        $this->keepPurchase(true);
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 201, ['id' => A::id('signature'), 'etag' => '"r41195321785351420e1b85bda88be1d7"', 'personId' => $this->personId, 'documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'guardianPersonId' => null, 'signer' => 'person', 'place' => 'portal', 'credentialType' => null, 'nameAsSigned' => 'Sample Member', 'signedAt' => A::MOMENT, 'voided' => false, 'hasScan' => false, 'counts' => true]);
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));

        $this->post($this->agreementPath().'/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member'])->assertRedirect($this->purchasePath());

        $this->assertSame(['documentId' => 'liabilityWaiverxxxxxxx', 'versionNumber' => 3, 'nameAsSigned' => 'Sample Member'], $this->api->callsTo('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures')[0]['body']);
        $this->assertSame([], $this->api->callsTo('POST', $this->purchaseApi().'/agreementSignatures'));
    }

    public function test_signed_in_a_document_that_no_longer_asks_one_goes_on_to_the_purchase_with_the_servers_words_as_its_refusal(): void
    {
        $this->signInAsMember();
        $this->keepPurchase(true);
        $words = 'This is no longer asked of you. Nothing was signed.';
        $this->api->respond('POST', '/api/v1/people/'.$this->personId.'/agreementSignatures', 422, A::refusal('unknownReference', $words, ['documentId' => 'This agreement is no longer asked.']));

        $this->post($this->agreementPath().'/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Member'])
            ->assertRedirect($this->purchasePath())->assertSessionMissing('admin.done');

        $this->assertSame(['form' => ShowJoining::FORM, 'code' => 'unknownReference', 'message' => $words, 'fields' => []], session(AdminFeedback::REFUSAL), 'The purchase\'s page draws it as its refusal.');
    }

    public function test_an_old_signing_step_address_naming_a_key_answers_a_permanent_redirect_to_the_purchase(): void
    {
        $old = $this->purchasePath().'/agreements/liabilityWaiver/versions/3';

        $this->get($old)->assertStatus(301)->assertRedirect($this->purchasePath());
        $this->post($old.'/signature', ['nameAsSigned' => 'Sample Visitor'])->assertStatus(301)->assertRedirect($this->purchasePath());
        $this->assertSame([], $this->api->callsTo('POST', $this->purchaseApi().'/agreementSignatures'));
    }

    public function test_a_refused_signature_comes_back_to_the_page_in_the_servers_words(): void
    {
        $this->keepPurchase();
        $this->api->respond('POST', $this->purchaseApi().'/agreementSignatures', 409, A::refusal('versionNotCurrent', 'A newer version of this agreement has taken effect. Read it and sign that one.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked()]));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, self::agreementText());

        $this->post($this->agreementPath().'/signature', ['idempotencyKey' => str_repeat('ef', 16), AgreementTick::FIELD => '1', 'nameAsSigned' => 'Sample Visitor'])->assertRedirect($this->agreementPath());

        $this->get($this->agreementPath())->assertSeeInOrder(['A newer version of this agreement has taken effect.', 'value="Sample Visitor"'], false);
    }

    public function test_a_signature_sent_without_the_box_ticked_is_not_made_and_the_page_says_so(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked()]));
        $this->api->respond('GET', '/api/v1/documents/liabilityWaiverxxxxxxx/versions/3', 200, self::agreementText());

        $this->post($this->agreementPath().'/signature', ['idempotencyKey' => str_repeat('ef', 16), 'nameAsSigned' => 'Sample Visitor'])->assertStatus(303)->assertRedirect($this->agreementPath());

        $this->assertSame([], $this->api->callsTo('POST', $this->purchaseApi().'/agreementSignatures'), 'Nothing is signed without the box ticked.');
        $page = $this->get($this->agreementPath())->assertSeeInOrder([AgreementTick::NOT_TICKED, 'aria-invalid="true"', 'Tick this box to sign.', 'value="Sample Visitor"'], false);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'Tick this box to sign.'), 'The box\'s own line is shown once.');
    }

    public function test_the_open_purchase_shows_what_is_paid_and_asks_the_agreements_signed_before_any_button(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked()]));

        $html = (string) $this->get($this->purchasePath())->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();

        $this->assertInOrder($html, ['Joining', 'Sample monthly plan', 'Sign the agreements', 'Sample monthly plan, first month', '$50.00', 'Total', '$50.00', 'Finish by',
            'Liability waiver', 'href="'.$this->agreementPath().'"', 'Read and sign', 'Sign each agreement above first. Then you can pay.']);
        $this->assertStringNotContainsString('data-testid="joinPayForm"', $html);
        $this->assertStringContainsString('<title>Joining · Sample organization</title>', $html, 'The title ends with the organization\'s name from its setting.');
        $this->assertStringContainsString('<span class="mh-header__name">Sample organization</span>', $html);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/checkoutState'), 'How checkout stands is read only where the page can pay.');
    }

    public function test_a_purchase_that_asks_no_agreement_draws_no_step_of_signing(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', []));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r3d4c2b2ecd9d65560205c7db00d220d6"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);

        $html = (string) $this->get($this->purchasePath())->assertOk()->getContent();

        $this->assertInOrder($html, ['data-testid="joinSteps"', 'Your details</li>', 'aria-current="step"', 'Pay</li>', '</ol>']);
        $this->assertStringNotContainsString('Sign the agreements', $html);
    }

    public function test_once_signed_the_purchase_has_one_button_that_pays(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r3d4c2b2ecd9d65560205c7db00d220d6"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);

        $html = (string) $this->get($this->purchasePath())->assertOk()->getContent();

        $this->assertPlainPage($html);
        $this->assertInOrder($html, ['Signed', 'action="'.$this->purchasePath().'/checkouts"', 'name="shownTotal" value="5000 USD"', 'You type your card on the next page. It is then saved, and your renewals are charged to it.', 'Pay $50.00</button>']);
    }

    public function test_a_buyers_credit_is_shown_below_the_total_and_pay_carries_what_is_due(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)], 5000, ['creditApplied' => ['amount' => 1200, 'currency' => 'USD'], 'amountDue' => ['amount' => 3800, 'currency' => 'USD']]));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r3d4c2b2ecd9d65560205c7db00d220d6"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);

        $html = (string) $this->get($this->purchasePath())->assertOk()->getContent();
        $this->assertInOrder($html, ['Total', '$50.00', 'Credit', '−$12.00', 'You pay', '$38.00', 'name="shownTotal" value="3800 USD"', 'Pay $38.00</button>']);
    }

    public function test_a_joining_the_buyers_credit_covers_is_finished_with_no_payment(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)], 5000, ['creditApplied' => ['amount' => 5000, 'currency' => 'USD'], 'amountDue' => ['amount' => 0, 'currency' => 'USD']]));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r3d4c2b2ecd9d65560205c7db00d220d6"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
        $covered = (string) $this->get($this->purchasePath())->assertOk()->getContent();
        $this->assertInOrder($covered, ['Credit', '−$50.00', 'You pay', '$0.00', 'Your credit covers it, so there is nothing to pay.', 'Finish joining']);
        $this->assertStringNotContainsString('name="shownTotal"', $covered);
    }

    public function test_a_joining_paid_with_credit_says_so_and_that_its_receipt_is_on_its_way(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('completed', [self::asked(signed: true)], 5000, ['creditApplied' => ['amount' => 5000, 'currency' => 'USD'], 'amountDue' => ['amount' => 0, 'currency' => 'USD']]));

        $this->get($this->purchasePath())->assertOk()->assertSee('It was paid with your credit, and your receipt is on its way.');
    }

    public function test_a_free_joining_promises_no_receipt(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('completed', [self::asked(signed: true)], 0));

        $this->get($this->purchasePath())->assertOk()->assertSee('Welcome. Your membership has started.')->assertDontSee('receipt is on its way');
    }

    public function test_a_total_changed_since_the_page_was_drawn_draws_it_again_with_the_servers_words_and_a_press_without_the_total_calls_nothing(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', $this->purchaseApi().'/checkouts', 409, A::refusal('priceChanged', 'This costs $60.00. Check the amount and try again.'));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r3d4c2b2ecd9d65560205c7db00d220d6"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);

        $this->post($this->purchasePath().'/checkouts', ['idempotencyKey' => str_repeat('ab', 16)])->assertRedirect($this->purchasePath());
        $this->assertSame([], $this->api->callsTo('POST', $this->purchaseApi().'/checkouts'), 'A press without the total sends nothing.');

        $this->post($this->purchasePath().'/checkouts', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '5000 USD'])->assertRedirect($this->purchasePath());
        $this->get($this->purchasePath())->assertOk()->assertSeeInOrder(['data-code="priceChanged"', 'This costs $60.00. Check the amount and try again.', 'name="shownTotal" value="5000 USD"'], false);
    }

    public function test_while_payments_cannot_be_taken_the_purchase_says_so_and_draws_no_button(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"rc51b21e119f41b0c4171227f2c8891c8"', 'state' => 'paused', 'challenge' => null, 'pausedAt' => A::MOMENT, 'pauseCause' => 'byHand']);

        $this->get($this->purchasePath())->assertOk()->assertSee('Payments cannot be accepted here just now.')->assertDontSee('data-testid="joinPayForm"', false);
    }

    public function test_while_a_check_is_asked_the_pay_form_draws_it_with_pay_disabled_and_the_press_sends_its_answer(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r5243e8aa2932f6b0dabe890d2ec2b254"', 'state' => 'open', 'challenge' => ['etag' => '"r37e9aacfb05b4093849187391791f6b0"', 'challengeId' => 'aChallengeId', 'parameters' => [
            'scriptUrl' => 'https://checks.example.net/api.js', 'widgetClass' => 'service-check', 'renderFunction' => 'checks.render', 'siteKey' => 'aSiteKey',
        ]], 'pausedAt' => null, 'pauseCause' => null]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', $this->purchaseApi().'/checkouts', 201, $this->purchaseStarted());

        $page = $this->get($this->purchasePath())->assertOk();
        $this->post($this->purchasePath().'/checkouts', ['shownTotal' => '5000 USD', 'challengeAnswer' => 'aChallengeId.aToken'])->assertRedirect('/checkout/'.$this->checkoutId);

        $html = (string) $page->getContent();
        $this->assertInOrder($html, ['action="'.$this->purchasePath().'/checkouts"', 'name="challengeAnswer"', 'data-mh-challenge="aChallengeId"', '&quot;siteKey&quot;:&quot;aSiteKey&quot;', 'disabled data-mh-challenge-send="aChallengeId"']);
        $this->assertStringContainsString("frame-src 'self' https://checks.example.net;", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertSame('aChallengeId.aToken', $this->api->callsTo('POST', $this->purchaseApi().'/checkouts')[0]['body']['challengeAnswer'] ?? null);
    }

    public function test_while_a_check_is_asked_with_none_for_this_caller_the_pay_form_is_drawn_as_ever(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r5243e8aa2932f6b0dabe890d2ec2b254"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());

        $page = $this->get($this->purchasePath())->assertOk()->assertSee('data-testid="joinPayForm"', false)
            ->assertDontSee('data-mh-challenge', false)->assertDontSee(CheckoutWords::CHALLENGED);
        $this->assertSame([['use' => 'recurringCharges']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'), 'The page asks the column of the joining\'s checkoutUse.');

        $this->assertStringNotContainsString('checks.example.net', (string) $page->headers->get('Content-Security-Policy'));
    }

    public function test_the_press_starts_the_purchases_checkout_with_a_plugin_that_saves_the_card_and_hands_over_to_the_checkout_page(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, ['items' => [
            ['id' => A::id('noSaving'), 'etag' => '"r2c902cfef5acb51b7b6cab066862e0ce"', 'name' => 'Sample payments that save nothing', 'presents' => 'fields', 'savesMethod' => false],
            ['id' => $this->pluginId, 'etag' => '"rc432850ebde5bbea2d605d12dc74c0e8"', 'name' => 'Sample payments', 'presents' => 'fields', 'savesMethod' => true],
        ]]);
        $this->api->respond('POST', $this->purchaseApi().'/checkouts', 201, $this->purchaseStarted());
        $key = str_repeat('ab', 16);

        $this->post($this->purchasePath().'/checkouts', ['idempotencyKey' => $key, 'shownTotal' => '5000 USD'])->assertStatus(303)->assertRedirect('/checkout/'.$this->checkoutId);

        $call = $this->api->callsTo('POST', $this->purchaseApi().'/checkouts')[0];
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'pluginId' => $this->pluginId, 'expectedTotal' => ['amount' => 5000, 'currency' => 'USD']], CheckoutWayBack::without($call['body']));
        $this->assertSame($key, $call['headers']['Idempotency-Key'] ?? null);
        $kept = $this->app->make(Session::class)->get(CheckoutSessions::SESSION)[$this->checkoutId] ?? [];
        $this->assertSame([$this->purchasePath(), JoinSteps::BACK_LABEL], [$kept['backTo'] ?? null, $kept['backLabel'] ?? null], 'The checkout page comes back to the purchase.');
        $this->assertSame([['use' => 'recurringCharges']], array_column($this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'query'), 'The press asks the column of the joining\'s checkoutUse.');
    }

    public function test_the_checkout_page_a_purchase_leads_to_allows_the_hosts_its_plugin_names(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $checkout = ['etag' => '"rb97146b82b647a20df25fe0593132740"', ...$this->checkout('open', null, self::fieldsWithHosts(), true, 5000), 'purpose' => 'purchase', 'purchaseId' => $this->purchaseId];
        $this->api->respond('POST', $this->purchaseApi().'/checkouts', 201, ['checkout' => $checkout, 'secret' => self::SECRET]);

        $this->post($this->purchasePath().'/checkouts', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '5000 USD'])->assertRedirect('/checkout/'.$this->checkoutId);

        $this->assertTheCheckoutPageAllowsItsPluginsHosts($checkout);
    }

    public function test_a_refused_start_of_the_checkout_comes_back_in_the_servers_words_with_the_way_to_sign_in(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', $this->purchaseApi().'/checkouts', 409, A::refusal('accountExists', 'An account with this email address exists already. Sign in and join as yourself.'));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r3d4c2b2ecd9d65560205c7db00d220d6"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);

        $this->post($this->purchasePath().'/checkouts', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '5000 USD'])->assertRedirect($this->purchasePath());

        $this->get($this->purchasePath())->assertSeeInOrder(['An account with this email address exists already.', 'href="/signIn?returnTo=%2Fjoin%2Fplans%2F'.$this->planId.'"'], false);
    }

    public function test_with_nothing_to_pay_one_press_finishes_joining(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [], 0));
        $this->api->respond('POST', $this->purchaseApi().'/complete', 200, $this->purchase('completed', [], 0));

        $this->get($this->purchasePath())->assertSeeInOrder(['There is nothing to pay.', 'Finish joining</button>'], false)->assertDontSee('data-testid="joinPayForm"', false);
        $this->post($this->purchasePath().'/completion', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16)])->assertRedirect($this->purchasePath());

        $this->assertSame(['secret' => self::PURCHASE_SECRET], $this->api->callsTo('POST', $this->purchaseApi().'/complete')[0]['body']);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/checkoutState'));
    }

    public function test_once_paid_a_visitor_is_told_they_are_a_member_and_what_comes_next(): void
    {
        $this->keepPurchase(email: 'visitor@example.org');
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('completed', [self::asked(signed: true)]));

        $html = (string) $this->get($this->purchasePath())->assertOk()->getContent();

        $this->assertInOrder($html, ['You are a member', 'Welcome. Your membership has started', 'What comes next', 'Open the email we sent to visitor@example.org, and press its link to set your password', 'Come to an orientation', 'access card', 'Member prices', 'See classes and events']);
        $this->assertStringNotContainsString('Go to your home page', $html);
    }

    public function test_choose_another_plan_lets_the_joining_go_and_goes_to_the_plans(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [], 0));
        $this->api->respond('POST', $this->purchaseApi().'/cancel', 200, $this->purchase('canceled', [], 0));

        $this->get($this->purchasePath())->assertOk()->assertSeeInOrder(['action="/join/purchases/'.$this->purchaseId.'/cancellation"', 'Choose another plan</button>'], false);
        $this->post($this->purchasePath().'/cancellation', ['etag' => '"rTestTag"'])->assertStatus(303)->assertRedirect('/join');

        $this->assertSame(['secret' => self::PURCHASE_SECRET], $this->api->callsTo('POST', $this->purchaseApi().'/cancel')[0]['body']);
    }

    public function test_a_refused_choice_of_another_plan_comes_back_in_the_servers_words(): void
    {
        $this->keepPurchase();
        $this->api->respond('POST', $this->purchaseApi().'/cancel', 409, A::refusal('paymentUnderWay', 'The payment for this is still going through. Wait for it to finish.'));
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [], 0));

        $this->post($this->purchasePath().'/cancellation', ['etag' => '"rTestTag"'])->assertRedirect($this->purchasePath());

        $this->get($this->purchasePath())->assertOk()->assertSee('The payment for this is still going through. Wait for it to finish.');
    }

    public function test_once_paid_a_person_signed_in_is_led_to_their_home_and_sent_no_set_up_link(): void
    {
        $this->signInAsMember();
        $this->keepPurchase(true);
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('completed'));

        $html = (string) $this->get($this->purchasePath())->assertOk()->getContent();

        $this->assertInOrder($html, ['You are a member', 'Come to an orientation', 'Go to your home page']);
        $this->assertStringNotContainsString('set your password', $html);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function ended(): array
    {
        return ['run out' => ['expired', 'The time to finish has expired'], 'stopped' => ['canceled', 'This joining was stopped']];
    }

    #[DataProvider('ended')]
    public function test_a_purchase_that_ran_out_or_was_stopped_says_nothing_was_charged_and_starts_again(string $state, string $title): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase($state));

        $this->get($this->purchasePath())->assertOk()->assertSeeInOrder([$title, 'Nothing was charged', 'href="/join/plans/'.$this->planId.'"', 'Start again'], false)
            ->assertDontSee('data-testid="joinPayForm"', false);
    }

    #[DataProvider('refundStates')]
    public function test_a_purchase_paid_and_not_given_says_where_the_money_is_as_the_server_says(string $state, string $words): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('unfulfilled', fields: ['refund' => RefundStates::refund($state)]));

        $this->get($this->purchasePath())->assertOk()->assertSeeInOrder(['Your membership could not be started', 'You were charged', 'The plan was withdrawn while the payment went through.', $words])
            ->assertDontSee('An admin will be in touch')->assertDontSee('The money is kept for you');
    }

    public function test_a_purchase_paid_and_not_given_with_no_refund_answered_says_the_reason_alone(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('unfulfilled'));

        $this->get($this->purchasePath())->assertOk()->assertSeeInOrder(['You were charged', 'The plan was withdrawn while the payment went through.'])
            ->assertDontSee('data-testid="joinRefund"', false)->assertDontSee('Do not pay again.');
    }

    public function test_a_joining_this_browser_did_not_start_is_not_reached_and_nothing_is_called(): void
    {
        $this->get($this->purchasePath())->assertNotFound()->assertSee('This joining cannot be found here')->assertSee('Start again');
        $this->get($this->agreementPath())->assertNotFound();
        $this->post($this->agreementPath().'/signature', ['nameAsSigned' => 'Someone'])->assertNotFound();
        $this->post($this->purchasePath().'/checkouts')->assertNotFound();
        $this->post($this->purchasePath().'/completion')->assertNotFound();

        $this->assertSame([], array_values(array_filter($this->api->calls, static fn (array $call): bool => str_starts_with($call['path'], '/api/v1/purchases'))));
    }

    public function test_a_joining_the_server_no_longer_has_is_the_same_page(): void
    {
        $this->keepPurchase();
        $this->api->respond('GET', $this->purchaseApi(), 404, A::refusal('notFound', 'There is no such purchase.'));

        $this->get($this->purchasePath())->assertNotFound()->assertSee('This joining cannot be found here');
    }

    public function test_a_visitors_joining_shows_the_address_back_and_the_press_asks_no_tick(): void
    {
        $this->keepPurchase(email: 'visitor@example.org');
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open', [self::asked(signed: true)]));
        $this->api->respond('GET', '/api/v1/checkoutState', 200, ['etag' => '"r3d4c2b2ecd9d65560205c7db00d220d6"', 'state' => 'open', 'challenge' => null, 'pausedAt' => null, 'pauseCause' => null]);
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
        $this->api->respond('POST', $this->purchaseApi().'/checkouts', 201, $this->purchaseStarted());

        $html = (string) $this->get($this->purchasePath())->assertOk()->getContent();
        $this->assertInOrder($html, ['Your email address', 'We will send your confirmation to', 'visitor@example.org', 'It is the only way to reach your new account.',
            'action="'.$this->purchasePath().'/address"', 'Edit', 'action="'.$this->purchasePath().'/checkouts"', 'Pay $50.00</button>']);
        $this->assertPlainPage($html);
        $this->assertStringNotContainsString('type="checkbox"', $html, 'No tick stands in for typing the address again.');
        $this->assertStringNotContainsString('This address is right', $html);

        $this->post($this->purchasePath().'/checkouts', ['idempotencyKey' => str_repeat('ab', 16), 'shownTotal' => '5000 USD'])->assertStatus(303)->assertRedirect('/checkout/'.$this->checkoutId);
        $this->assertSame(['secret' => self::PURCHASE_SECRET, 'pluginId' => $this->pluginId, 'expectedTotal' => ['amount' => 5000, 'currency' => 'USD']], CheckoutWayBack::without($this->api->callsTo('POST', $this->purchaseApi().'/checkouts')[0]['body']), 'The call takes nothing for a tick.');
    }

    public function test_change_it_lets_the_joining_go_and_draws_the_form_with_the_address_put_back(): void
    {
        $this->keepPurchase(email: 'mistyped@example.org');
        $this->api->respond('POST', $this->purchaseApi().'/cancel', 200, $this->purchase('canceled'));
        $this->api->respond('GET', '/api/v1/plans/'.$this->planId, 200, $this->plan());

        $this->post($this->purchasePath().'/address', ['etag' => '"rTestTag"'])->assertStatus(303)->assertRedirect('/join/plans/'.$this->planId);

        $this->assertSame(['secret' => self::PURCHASE_SECRET], $this->api->callsTo('POST', $this->purchaseApi().'/cancel')[0]['body']);
        $this->assertSame([], $this->app->make(Session::class)->get(PurchaseSessions::SESSION), 'This browser forgets the joining let go.');
        $this->get('/join/plans/'.$this->planId)->assertOk()->assertSee('value="mistyped@example.org"', false);
        $this->get('/join/plans/'.$this->planId)->assertOk()->assertDontSee('mistyped@example.org');
    }

    public function test_a_paid_joining_is_drawn_for_half_an_hour_and_then_forgotten_with_its_checkouts(): void
    {
        $this->keepPurchase(email: 'visitor@example.org', more: [CheckoutSessions::SESSION => [$this->checkoutId => (new KeptCheckout($this->checkoutId, self::SECRET, null, null, $this->purchasePath(), JoinSteps::BACK_LABEL))->toArray()]]);
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('completed'));

        $this->get($this->purchasePath())->assertOk()->assertSee('Welcome. Your membership has started')->assertSee('data-testid="joinDoneButton"', false);
        $this->travel(29)->minutes();
        $this->get($this->purchasePath())->assertOk()->assertSee('Welcome. Your membership has started');
        $this->travel(2)->minutes();
        $this->get($this->purchasePath())->assertNotFound()->assertSee('This joining cannot be found here');

        $this->assertSame([], $this->app->make(Session::class)->get(PurchaseSessions::SESSION));
        $this->assertSame([], $this->app->make(Session::class)->get(CheckoutSessions::SESSION), 'Its checkout goes with it.');
    }

    public function test_done_leaves_a_joining_still_open(): void
    {
        $this->keepPurchase(email: 'visitor@example.org');
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('open'));

        $this->post($this->purchasePath().'/done')->assertStatus(303)->assertRedirect($this->purchasePath());

        $this->assertNotSame([], $this->app->make(Session::class)->get(PurchaseSessions::SESSION), 'A joining still open is kept.');
    }

    public function test_done_forgets_a_joining_paid_and_not_given_at_once(): void
    {
        $this->keepPurchase(email: 'visitor@example.org');
        $this->api->respond('GET', $this->purchaseApi(), 200, $this->purchase('unfulfilled'));

        $this->post($this->purchasePath().'/done')->assertStatus(303)->assertRedirect('/join');

        $this->assertSame([], $this->app->make(Session::class)->get(PurchaseSessions::SESSION));
        $this->get($this->purchasePath())->assertNotFound();
    }

    /**
     * What startPurchaseCheckout answers: the checkout, for the purchase, and its secret.
     *
     * @return array<string, mixed>
     */
    private function purchaseStarted(): array
    {
        return ['checkout' => ['etag' => '"rab2869168be51c5c2e78d48352357b5f"', ...$this->checkout('open', null, self::fields(), true, 5000), 'purpose' => 'purchase', 'purchaseId' => $this->purchaseId], 'secret' => self::SECRET];
    }

    /**
     * Each place the server says the money is, with the sentence drawn for it.
     *
     * @return array<string, array{string, string}>
     */
    public static function refundStates(): array
    {
        return RefundStates::states();
    }
}
