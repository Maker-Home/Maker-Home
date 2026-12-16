<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Http\Controllers\Public\Join\ShowJoining;
use App\Services\Purchases\DiscountCodeWords;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\InPlace;

/**
 * The join page's forms send back the version tag of the purchase as the page read it, in If-Match
 * (docs/design.md API-26, App\Support\Admin\RecordTags), so a payer completes what they were shown. A code
 * applied in place redraws every form that carries the tag, so the next press sends the tag of the purchase
 * as it now stands; a completion over a version changed since is drawn in the server's words on the page,
 * drawn again from the purchase as it stands.
 */
final class JoinRecordTagsTest extends JoinTestCase
{
    /** The version tag of the purchase once a code is on it. */
    private const string WITH_CODE = '"r5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c5c"';

    /** The server's words for a save over a version changed since. */
    private const string CHANGED = 'Someone changed this since you opened it. Open it again and make your change there.';

    public function test_a_code_is_applied_with_the_tag_the_page_was_drawn_with_and_every_form_redrawn_carries_the_new_one(): void
    {
        $this->keepPurchase(email: 'visitor@example.org');
        $drawn = $this->purchase('open', [self::asked(signed: true)]);
        $withCode = [...$this->purchase('open', [self::asked(signed: true)], 4000, ['discountCodeApplied' => true]), 'etag' => self::WITH_CODE];
        $this->api->respond('GET', $this->purchaseApi(), 200, $drawn);
        $this->api->respond('PUT', $this->purchaseApi().'/discountCode', 200, $withCode);
        $this->api->respond('GET', $this->purchaseApi(), 200, $withCode);

        $before = (string) $this->get($this->purchasePath())->assertOk()->getContent();
        $this->call('PUT', $this->purchasePath().'/discount-code', ['etag' => $drawn['etag'], 'idempotencyKey' => str_repeat('ab', 16), DiscountCodeWords::FIELD => 'SPRING'],
            [], [], InPlace::pressed(ShowJoining::PRICE, url($this->purchasePath())));
        $parts = InPlace::parts((string) $this->get($this->purchasePath(), InPlace::read(ShowJoining::PRICE))->assertOk()->getContent(), ShowJoining::PRICE);

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($drawn['etag']).'">', $this->part($before, 'joinPrice'));
        $this->assertSame($drawn['etag'], $this->api->callsTo('PUT', $this->purchaseApi().'/discountCode')[0]['headers']['If-Match'] ?? null);
        foreach (['joinPrice', 'joinAnother'] as $id) {
            $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e(self::WITH_CODE).'">', $parts[$id], 'Each form redrawn carries the tag of the purchase with its code.');
        }
    }

    public function test_finishing_sends_the_tag_beside_its_key_and_a_change_made_since_is_drawn_with_the_purchase_as_it_stands(): void
    {
        $this->keepPurchase();
        $drawn = $this->purchase('open', [], 0);
        $this->api->respond('GET', $this->purchaseApi(), 200, $drawn);
        $this->api->respond('POST', $this->purchaseApi().'/complete', 412, A::refusal('changedSinceRead', self::CHANGED));
        $this->api->respond('GET', $this->purchaseApi(), 200, [...$this->purchase('open', [], 0), 'etag' => self::WITH_CODE]);

        $form = (string) $this->get($this->purchasePath())->assertOk()->getContent();
        $this->post($this->purchasePath().'/completion', ['etag' => $drawn['etag'], 'idempotencyKey' => str_repeat('cd', 16)])->assertRedirect($this->purchasePath());
        $again = (string) $this->get($this->purchasePath())->assertOk()->getContent();

        $this->assertStringContainsString('<input type="hidden" name="etag" value="'.e($drawn['etag']).'">', $this->part($form, 'joinPay'));
        $headers = $this->api->callsTo('POST', $this->purchaseApi().'/complete')[0]['headers'];
        $this->assertSame([$drawn['etag'], str_repeat('cd', 16)], [$headers['If-Match'] ?? null, $headers['Idempotency-Key'] ?? null]);
        $this->assertStringContainsString(self::CHANGED, $again);
        $this->assertStringContainsString('Finish joining</button>', $again, 'The page is drawn again from the purchase as it stands.');
    }
}
