<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\Admin\Money\DiscountCodes\ChangeDiscountCode;
use App\Http\Controllers\Admin\Money\DiscountCodes\DiscountCodeList;
use App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Kit\NoPermission;
use Dom\Element;
use Dom\HTMLDocument;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\IncludedPages;
use Tests\Support\InPlace;

/**
 * A discount code's page as its form, with the client faked: it steps through the list, Save sends only what was typed
 * otherwise than the code stands in one call with the tag the form was drawn with, a save over a code changed since is
 * refused, a person who may not change codes is drawn every field disabled and a form posted anyway sends nothing, and
 * End now is an act in More (PAY-17, ADM-1).
 */
final class DiscountCodePageTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with discount codes. */
    private const array TREASURER = ['money.discountCode.view', 'money.discountCodeClaim.view', 'money.discountCode.create', 'money.discountCode.edit', 'money.discountCode.delete', 'money.discountCodeClaim.delete'];

    /** A person who reads codes and their claims and changes nothing. */
    private const array VIEWER = ['money.discountCode.view', 'money.discountCodeClaim.view'];

    /** The tag the code is read with. */
    private const string TAG = '"r34fe921003864d9c64197d3beda3c039"';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->api->fallback('GET', '/api/v1/discountCodes/'.A::id('code').'/claims', 200, A::list([]));
    }

    public function test_the_list_declares_its_neighbors_and_its_rows_carry_its_address(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/discountCodes', 200, A::list([B::discountCode('code')], 'nextCodes'));

        $html = (string) $this->get('/admin/discount-codes?cursor=here')->assertOk()->getContent();

        $list = app(ListRegistry::class)->named(DiscountCodeList::ROUTE, DiscountCodeList::OPERATION);
        $this->assertSame(['listDiscountCodes', DiscountCodeList::class, [], null], [$list->operation, $list->neighbors, $list->filters, $list->search]);
        $this->assertStringContainsString('href="'.url(self::page()).'?'.ListUrl::FIELD.'='.rawurlencode('/admin/discount-codes?cursor=here').'"', $html);
        $this->assertSame([['cursor' => 'here', 'returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/discountCodes'), 'query'));
        $this->get('/admin/discount-codes?bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/discount-codes');
    }

    public function test_a_code_opened_from_the_list_steps_through_it_and_one_opened_directly_goes_back_to_discount_codes(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::path(), 200, self::code());
        $this->api->respond('GET', self::path().'/neighbors', 200, [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'SPRING-OFF'],
            'next' => ['id' => A::id('after'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => 'WINTER-OFF'],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $kept = ListUrl::FIELD.'='.rawurlencode('/admin/discount-codes');

        $html = (string) $this->get(self::page().'?'.$kept)->assertOk()->getContent();
        $this->assertSame([['readOrganization', 'readDiscountCode', 'listDiscountCodeClaims'], ['readDiscountCodeNeighbors']], $this->api->sentTogether, 'The neighbors are read once the code is given.');
        $direct = (string) $this->get(self::page())->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('GET', self::path().'/neighbors'), 'A page opened directly asks no neighbors.');
        $head = InPlace::part($html, 'codeHead');
        $this->assertStringContainsString('href="/admin/discount-codes" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/discount-codes/'.A::id('before')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/discount-codes/'.A::id('after')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('Next result: WINTER-OFF', $head);
        $this->assertStringContainsString('data-testid="place">2 of 3</span>', $head);
        $this->assertStringContainsString('action="'.url(self::page()).'?'.$kept.'"', $html, 'Save keeps the list\'s address.');
        $this->assertStringContainsString('action="'.url(self::page().'/end').'?'.$kept.'"', $html, 'End now keeps the list\'s address.');
        $alone = InPlace::part($direct, 'codeHead');
        $this->assertStringContainsString('href="http://localhost/admin/discount-codes" title="Back to Discount codes" data-testid="back"', $alone);
        $this->assertStringNotContainsString('data-testid="place"', $alone);
    }

    public function test_the_page_is_its_form_with_its_fields_open_save_and_discard_in_the_head_and_end_now_in_more(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::path(), 200, self::code(['usesAllowed' => null, 'endsOn' => '2030-12-31']));

        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $dom = self::dom($html);

        $head = InPlace::part($html, 'codeHead');
        $this->assertStringContainsString('data-mh-record-form="'.ShowDiscountCode::FORM_ID.'"', $head);
        $this->assertStringContainsString('<a href="#codeDetailsSection" id="codeDetailsSectionTab" role="tab" aria-controls="codeDetailsSection" aria-selected="true" data-mh-record-link="codeDetailsSection">Details', $head);
        $this->assertStringContainsString('<a href="#codeClaims" id="codeClaimsTab" role="tab" aria-controls="codeClaims" aria-selected="false" data-mh-record-link="codeClaims">Claims', $head);
        $this->assertNotNull($dom->querySelector('#codeHead [data-testid="save"]'));
        $this->assertNotNull($dom->querySelector('#codeHead [data-testid="discard"]'));
        $this->assertNotNull($dom->querySelector('#codeHead [data-testid="more"] [data-testid="endCode"]'), 'End now is in More.');
        $this->assertNull($dom->querySelector('[data-testid="editCode"]'), 'There is no Edit.');
        $form = $dom->querySelector('#codeDetails form#codeForm');
        $this->assertNotNull($form);
        $this->assertSame('PATCH', $form->querySelector('input[name="_method"]')?->getAttribute('value'));
        $this->assertSame(self::TAG, $form->querySelector('input[name="etag"]')?->getAttribute('value'));
        $this->assertNull($form->querySelector('section input[name="etag"]'), 'The tag stands outside the section.');
        $this->assertSame(['Sample discount', '', '1', '2000-01-01', '2030-12-31'], array_map(static fn (string $name): ?string => $form->querySelector('[name="'.$name.'"]')?->getAttribute('value'), ['words', 'usesAllowed', 'usesPerPerson', 'startsOn', 'endsOn']));
        $this->assertNull($form->querySelector('form'), 'No form stands inside the page\'s form.');
        $this->assertNotNull($form->querySelector('#codeUses'), 'The uses stand in a part of their own that holds no field.');
        $this->assertSame([], array_values(array_filter(iterator_to_array($form->querySelectorAll('[disabled]')), static fn (Element $element): bool => $element->getAttribute('type') !== 'hidden')), 'Every field is open.');
        $this->assertGreaterThan(strpos($html, 'id="codeDetails"'), strpos($html, 'id="codeClaims"'), 'The claims stand after the form.');
        $this->get(self::page().'/edit')->assertNotFound();
    }

    public function test_save_sends_only_what_was_typed_otherwise_with_the_forms_tag(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::path(), 200, self::code());
        $this->api->respond('PATCH', self::path(), 200, IncludedPages::fold(['etag' => '"r518f4489350697cedba64fb393702f86"', ...B::discountCode('code', ['usesAllowed' => null, 'endsOn' => '2030-12-31']), 'claims' => []], ['claims']));

        $this->patch(self::page(), self::typed(['usesAllowed' => '', 'endsOn' => '2030-12-31']))->assertRedirect(self::page());

        $calls = $this->api->callsTo('PATCH', self::path());
        $this->assertCount(1, $calls);
        $this->assertSame(['usesAllowed' => null, 'endsOn' => '2030-12-31'], $calls[0]['body'], 'A field typed as it stands is not sent.');
        $this->assertSame(self::TAG, $calls[0]['headers']['If-Match'] ?? null);
        $this->assertSame('Code saved', session('admin.done'));
    }

    public function test_each_field_typed_otherwise_is_sent_and_nothing_typed_otherwise_sends_nothing(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::path(), 200, self::code());
        $this->api->respond('GET', self::path(), 200, self::code());
        $this->api->respond('GET', self::path(), 200, self::code());
        $this->api->respond('PATCH', self::path(), 200, IncludedPages::fold(['etag' => '"r17e65486b79ecf493871f4fa6b5c1913"', ...B::discountCode('code', ['words' => 'Spring discount', 'usesPerPerson' => null, 'startsOn' => '2001-02-03']), 'claims' => []], ['claims']));

        $this->patch(self::page(), self::typed([]))->assertRedirect(self::page());
        $this->assertSame('Nothing changed', session('admin.done'));
        $this->assertCount(0, $this->api->callsTo('PATCH', self::path()));

        $this->patch(self::page(), self::typed(['words' => ' Spring discount ', 'usesPerPerson' => '', 'startsOn' => '2001-02-03']))->assertRedirect(self::page());
        $sent = $this->api->callsTo('PATCH', self::path());
        $this->assertCount(1, $sent);
        $this->assertSame(['words' => 'Spring discount', 'usesPerPerson' => null, 'startsOn' => '2001-02-03'], $sent[0]['body']);
        $typed = self::typed(['words' => 'Sample discount']);
        unset($typed['usesAllowed'], $typed['endsOn']);
        $this->patch(self::page(), $typed)->assertRedirect(self::page());
        $this->assertSame('Nothing changed', session('admin.done'), 'A field the form did not send is not read as empty: no limit is lifted for it.');
        $this->assertCount(1, $this->api->callsTo('PATCH', self::path()));
    }

    public function test_a_refusal_stands_at_its_field_with_what_was_typed_and_the_tag_it_was_sent_with(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::path(), 200, self::code());
        $this->api->respond('PATCH', self::path(), 400, A::refusal('invalidArgument', 'A code ends on or after the day it starts.', ['endsOn' => 'A code ends on or after the day it starts.']));

        $this->patch(self::page(), self::typed(['etag' => '"rSentWith"', 'words' => 'Typed words', 'endsOn' => '1999-01-01']))->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->assertOk()->getContent();
        $dom = self::dom($html);

        $endsOn = $dom->querySelector('#codeForm [name="endsOn"]');
        $this->assertNotNull($endsOn);
        $this->assertSame('true', $endsOn->getAttribute('aria-invalid'), 'The refusal stands at its field.');
        $this->assertStringContainsString('A code ends on or after the day it starts.', $html);
        $this->assertSame(['Typed words', '1999-01-01'], [$dom->querySelector('#codeForm [name="words"]')?->getAttribute('value'), $endsOn->getAttribute('value')]);
        $this->assertSame('"rSentWith"', $dom->querySelector('#codeForm input[name="etag"]')?->getAttribute('value'), 'The form keeps the tag it was sent with.');
        $this->assertNotNull($dom->querySelector('#codeHead[data-mh-record-changed]'), 'The head starts with its changes not saved.');
    }

    public function test_a_field_that_cannot_be_sent_sends_nothing_and_is_said_at_its_field(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::path(), 200, self::code());

        $this->patch(self::page(), self::typed(['words' => '', 'usesAllowed' => 'none']))->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->getContent();

        $this->assertStringContainsString('Say what the code is, as an invoice line shows it.', $html);
        $this->assertStringContainsString('Enter a whole number from 1, or leave it empty for no limit.', $html);
        $this->assertSame([], $this->api->callsTo('PATCH', self::path()));
    }

    public function test_a_save_over_a_code_changed_since_is_refused_with_what_was_typed_kept(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::path(), 200, self::code());
        $this->api->respond('PATCH', self::path(), 412, A::refusal('changedSinceRead', ChangeDiscountCode::CHANGED_SINCE));
        $this->api->respond('GET', self::path(), 200, self::code(['words' => 'Typed elsewhere']));
        $this->api->respond('GET', self::path(), 200, self::code(['words' => 'Typed elsewhere']));

        $this->patch(self::page(), self::typed(['etag' => '"rSentWith"', 'words' => 'Typed here']))->assertRedirect(self::page());
        $html = (string) $this->get(self::page())->getContent();
        $this->assertStringContainsString(e(ChangeDiscountCode::CHANGED_SINCE), $html);
        $this->assertSame('Typed here', self::dom($html)->querySelector('#codeForm [name="words"]')?->getAttribute('value'));
        $this->assertSame('"rSentWith"', self::dom($html)->querySelector('#codeForm input[name="etag"]')?->getAttribute('value'));

        // Typed back to how it was drawn, over a code another person changed: nothing differs from the code as it stands but the tag.
        $this->patch(self::page(), self::typed(['etag' => '"rSentWith"', 'words' => 'Typed elsewhere']))->assertRedirect(self::page());
        $this->assertNull(session('admin.done'), 'It is not answered as no change.');
        $this->assertCount(1, $this->api->callsTo('PATCH', self::path()));
        $this->assertStringContainsString(e(ChangeDiscountCode::CHANGED_SINCE), (string) $this->get(self::page())->getContent());
    }

    public function test_a_person_who_may_not_change_codes_is_drawn_every_field_save_and_end_now_disabled_and_a_form_posted_anyway_sends_nothing(): void
    {
        $this->signInHolding(self::VIEWER);
        $this->api->fallback('GET', self::path(), 200, self::code());

        $page = $this->get(self::page())->assertOk();
        $dom = self::dom((string) $page->getContent());

        self::assertControlDisabled($page, 'save');
        self::assertControlDisabled($page, 'endCode');
        foreach (['words', 'usesAllowed', 'usesPerPerson', 'startsOn', 'endsOn'] as $field) {
            $input = $dom->querySelector('#codeForm [name="'.$field.'"]');
            $this->assertNotNull($input, "{$field} is drawn, not left out.");
            $this->assertTrue($input->hasAttribute('disabled'), "{$field} is drawn disabled.");
        }
        $this->assertStringContainsString(NoPermission::WORDS, (string) $page->getContent());
        $this->assertNull($dom->querySelector('[data-testid="discard"]'), 'Discard applies only after a change.');

        $this->patch(self::page(), self::typed(['words' => 'Posted anyway']))->assertRedirect(self::page());
        $this->post(self::page().'/end', ['etag' => self::TAG]);
        $this->assertSame([], $this->api->callsTo('PATCH', self::path()), 'A Save posted anyway sends nothing.');
        $this->assertSame([], $this->api->callsTo('DELETE', self::path()), 'An End now posted anyway sends nothing.');
        $this->assertCount(1, $this->api->callsTo('GET', self::path()), 'Nothing about the code is read for it.');
    }

    public function test_end_now_is_an_act_that_redraws_the_head_and_the_form_and_is_not_drawn_on_an_ended_code(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', self::path(), 200, self::code());
        $this->api->respond('GET', self::path(), 200, self::code(['endedAt' => A::MOMENT]));
        $this->api->respond('DELETE', self::path(), 200, IncludedPages::fold(['etag' => '"rf98c5bace61d5d20f05a419f9fb50e24"', ...B::discountCode('code', ['endedAt' => A::MOMENT]), 'claims' => []], ['claims']));

        $live = self::dom((string) $this->get(self::page())->getContent());
        $end = $live->querySelector('#codeHead form[data-testid="endCode"], #codeHead [data-testid="endCode"] form');
        $this->assertNotNull($end);
        $this->assertSame(ShowDiscountCode::DETAILS, $end->getAttribute('data-mh-target'), 'End now redraws the head and the form, which asks first where it holds changes.');

        $this->post(self::page().'/end', ['etag' => self::TAG])->assertRedirect(self::page());
        $this->assertNull($this->api->callsTo('DELETE', self::path())[0]['body'], 'End now ends the code, and sends nothing but its address.');
        $this->assertSame(self::TAG, $this->api->callsTo('DELETE', self::path())[0]['headers']['If-Match'] ?? null);
        $ended = self::dom((string) $this->get(self::page())->getContent());

        $this->assertNull($ended->querySelector('[data-testid="endCode"]'), 'An ended code has no End now.');
        $this->assertNotNull($ended->querySelector('#codeForm [data-testid="endedAt"]'));
        $this->assertFalse($ended->querySelector('#codeForm [name="words"]')?->hasAttribute('disabled') ?? true, 'An ended code\'s fields can still be saved.');
    }

    public function test_a_refused_end_now_is_said_as_a_notice_when_it_acts_in_place(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::path(), 200, self::code());
        $this->api->respond('DELETE', self::path(), 412, A::refusal('changedSinceRead', ChangeDiscountCode::CHANGED_SINCE));
        $page = 'http://localhost'.self::page();

        $this->call('POST', $page.'/end', ['etag' => self::TAG], [], [], InPlace::pressed(ShowDiscountCode::DETAILS, $page))->assertRedirect($page);
        $html = (string) $this->get($page, InPlace::read(ShowDiscountCode::DETAILS))->assertOk()->getContent();

        $refusal = self::dom($html)->querySelector('[data-testid="refusal"][data-code="changedSinceRead"]');
        $this->assertNotNull($refusal);
        $this->assertTrue($refusal->hasAttribute('data-mh-notice'), 'It stands in neither part End now redraws, so it is said as a notice.');
        foreach (explode(' ', ShowDiscountCode::DETAILS) as $part) {
            $this->assertStringNotContainsString('data-code="changedSinceRead"', InPlace::part($html, $part));
        }
    }

    public function test_after_a_refused_save_the_head_is_marked_and_a_release_redraws_it_from_a_page_without_the_mark_and_not_the_form(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::path(), 200, self::code());
        $this->api->fallback('GET', self::path().'/claims', 200, A::list([B::claim('claim')]));
        $this->api->respond('PATCH', self::path(), 400, A::refusal('invalidArgument', 'A code ends on or after the day it starts.', ['endsOn' => 'A code ends on or after the day it starts.']));
        $this->api->respond('DELETE', '/api/v1/discountCodeClaims/'.A::id('claim'), 200, B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT]));
        $page = 'http://localhost'.self::page();

        $this->patch(self::page(), self::typed(['endsOn' => '1999-01-01']));
        $refused = self::dom((string) $this->get(self::page())->getContent());
        $this->call('POST', $page.'/claims/'.A::id('claim').'/release', ['etag' => self::TAG], [], [], InPlace::pressed(ShowDiscountCode::CLAIMS, $page))->assertNoContent();
        $read = (string) $this->get($page, InPlace::read(ShowDiscountCode::CLAIMS))->getContent();

        // The two facts the head's script stands on: the head drawn over the refusal is marked, and the head a
        // release redraws is not, while the form is no part of what it redraws. recordHead.js then carries the
        // mark onto the redrawn head on every page whose head names a form (the browser spec drives it).
        $this->assertNotNull($refused->querySelector('#codeHead[data-mh-record-form][data-mh-record-changed]'));
        $this->assertNull(self::dom($read)->querySelector('#codeHead[data-mh-record-changed]'));
        $this->assertArrayNotHasKey(ShowDiscountCode::FORM_PART, InPlace::parts($read, ShowDiscountCode::CLAIMS));
        $script = (string) file_get_contents(public_path('assets/recordHead.js'));
        $this->assertLessThan(strpos($script, "if (!head.hasAttribute('data-mh-record-renews'))"), strpos($script, "there.setAttribute('data-mh-record-changed', '')"), 'The mark is carried before, and whether or not, the head renews the tag.');
    }

    public function test_a_code_opened_from_another_admin_page_goes_back_there_and_a_release_keeps_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::path(), 200, self::code());
        $this->api->fallback('GET', self::path().'/claims', 200, A::list([B::claim('claim')]));
        $this->api->respond('DELETE', '/api/v1/discountCodeClaims/'.A::id('claim'), 200, B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT]));
        $from = '/admin/people/'.A::id('payer');
        $kept = '?'.ListUrl::FIELD.'='.rawurlencode($from);

        $this->get(self::page(), ['Referer' => 'http://localhost'.$from])->assertRedirect('http://localhost'.self::page().$kept);
        $html = (string) $this->get(self::page().$kept)->assertOk()->getContent();
        $release = url(self::page().'/claims/'.A::id('claim').'/release').$kept;

        $this->assertStringContainsString('href="'.e($from).'" title="Back to the page you came from" data-testid="back"', InPlace::part($html, 'codeHead'));
        $this->assertStringContainsString('action="'.e($release).'"', $html, 'Release carries where the page was opened from.');
        $this->post($release, ['etag' => self::TAG])->assertRedirect('http://localhost'.self::page().$kept);
    }

    public function test_release_names_the_claims_the_head_and_the_uses_and_never_the_form(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', self::path(), 200, self::code());
        $this->api->fallback('GET', self::path().'/claims', 200, A::list([B::claim('claim')]));

        $dom = self::dom((string) $this->get(self::page())->getContent());

        $release = $dom->querySelector('[data-testid="claimRow"] form');
        $this->assertNotNull($release);
        $this->assertSame(ShowDiscountCode::CLAIMS, $release->getAttribute('data-mh-target'));
        $this->assertStringNotContainsString(ShowDiscountCode::FORM_PART, ShowDiscountCode::CLAIMS);
    }

    public function test_a_new_code_is_made_on_a_page_of_its_own_whose_refusal_keeps_what_was_typed(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/discountCodes', 409, A::refusal('codeTaken', 'That code is taken. Choose another.', ['code' => 'That code is taken. Choose another.']));

        $html = (string) $this->get('/admin/discount-codes/new')->assertOk()->getContent();
        $dom = self::dom($html);
        $head = InPlace::part($html, 'newCodeHead');
        $this->assertStringContainsString('href="http://localhost/admin/discount-codes" title="Back to Discount codes" data-testid="back"', $head);
        $this->assertSame('Create', trim((string) $dom->querySelector('#newCodeHead [data-testid="save"]')?->textContent));
        $this->assertNull($dom->querySelector('#newCodeHead [data-testid="more"]'), 'A new record\'s page has no More.');
        $this->assertNull($dom->querySelector('#newCodeHead [data-testid="discard"]'), 'A new record\'s page has no Discard.');
        $this->assertTrue($dom->querySelector('form#newCodeForm')?->hasAttribute('data-mh-page') ?? false, 'Its answer is another address.');
        $this->assertStringNotContainsString('data-mh-modal-body', $html);

        $this->post('/admin/discount-codes', ['code' => 'TAKEN-CODE', 'words' => 'Typed words', 'off' => 'share', 'shareOff' => '25'])->assertRedirect('/admin/discount-codes/new');
        $again = self::dom((string) $this->get('/admin/discount-codes/new')->getContent());
        $this->assertSame(['', 'Typed words', '25'], [$again->querySelector('[name="code"]')?->getAttribute('value'), $again->querySelector('[name="words"]')?->getAttribute('value'), $again->querySelector('[name="shareOff"]')?->getAttribute('value')]);
        $this->assertSame('true', $again->querySelector('[name="code"]')?->getAttribute('aria-invalid'), 'The refused code stands at its field, and is not drawn back.');
        $this->assertNotNull($again->querySelector('#newCodeHead[data-mh-record-changed]'));
    }

    public function test_a_new_codes_page_is_drawn_disabled_for_a_person_who_may_not_make_codes(): void
    {
        $this->signInHolding(self::VIEWER);

        $page = $this->get('/admin/discount-codes/new')->assertOk();

        self::assertControlDisabled($page, 'save');
        $this->assertTrue(self::dom((string) $page->getContent())->querySelector('form#newCodeForm fieldset')?->hasAttribute('disabled') ?? false);
    }

    public function test_a_new_code_for_an_affiliation_offers_the_types_and_sends_the_type_and_applies_by_itself(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.affiliationType.view']);
        $this->api->respond('GET', '/api/v1/affiliationTypes', 200, A::list([['id' => A::id('student'), 'etag' => '"r45e31f1dc70ebe9c95bcf4bb3ddb7bfe"', 'name' => 'Student', 'retiredAt' => null, 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT]]));

        $dom = self::dom((string) $this->get('/admin/discount-codes/new')->assertOk()->getContent());
        $this->assertSame('Student', trim((string) $dom->querySelector('select[name="affiliationTypeId"] option[value="'.A::id('student').'"]')?->textContent));
        $this->assertNotNull($dom->querySelector('input[name="appliesByItself"][type="checkbox"]'));
        $this->assertSame('appliesByItself:', $dom->querySelector('[data-testid="usesFields"]')?->getAttribute('data-mh-enabled-when'), 'The uses are disabled while it applies by itself.');

        $this->api->respond('POST', '/api/v1/discountCodes', 201, B::discountCode('code'));
        $this->post('/admin/discount-codes', ['code' => 'STUDENT-PRICE', 'words' => 'Student price', 'off' => 'share', 'shareOff' => '20', 'affiliationTypeId' => A::id('student'), 'appliesByItself' => '1', 'currency' => 'USD']);
        $sent = $this->api->callsTo('POST', '/api/v1/discountCodes')[0]['body'];
        $this->assertSame([A::id('student'), true], [$sent['affiliationTypeId'] ?? null, $sent['appliesByItself'] ?? null]);
    }

    /**
     * The code's page.
     */
    private static function page(): string
    {
        return '/admin/discount-codes/'.A::id('code');
    }

    /**
     * The code's path on the API.
     */
    private static function path(): string
    {
        return '/api/v1/discountCodes/'.A::id('code');
    }

    /**
     * The code as reading it answers, with no claim.
     *
     * @param  array<string, mixed>  $fields  Fields over the sample's.
     * @return array<string, mixed>
     */
    private static function code(array $fields = []): array
    {
        return IncludedPages::fold(['etag' => '"r4dd4589c9b9799325e50c08b811878dd"', ...B::discountCode('code', $fields), 'claims' => []], ['claims']);
    }

    /**
     * What the page's form sends, the fields as drawn from the sample code but those given, with a tag.
     *
     * @param  array<string, string>  $fields  Fields typed otherwise.
     * @return array<string, string>
     */
    private static function typed(array $fields): array
    {
        return ['etag' => self::TAG, 'words' => 'Sample discount', 'usesAllowed' => '10', 'usesPerPerson' => '1', 'startsOn' => '2000-01-01', 'endsOn' => '', ...$fields];
    }

    /**
     * A page as a document.
     *
     * @param  string  $html  The page.
     */
    private static function dom(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }
}
