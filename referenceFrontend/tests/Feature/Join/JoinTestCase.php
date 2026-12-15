<?php

declare(strict_types=1);

namespace Tests\Feature\Join;

use App\Services\Purchases\KeptPurchase;
use App\Services\Purchases\PurchaseSessions;
use Psr\Clock\ClockInterface;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\CreditAnswers;

/**
 * What the tests of joining online share: the API faked by route, and the answers of the plans, of a
 * purchase and of an agreement's version, each as the contract gives it. Unless a test says otherwise,
 * one agreement holds memberships, from a year before today, so joining asks it.
 */
abstract class JoinTestCase extends CheckoutTestCase
{
    /** The secret a purchase of these tests was started with, which no browser holds. */
    public const string PURCHASE_SECRET = 'aPurchaseSecretOfTheTestsThatNoBrowserHolds01';

    /** The plan joined. */
    protected string $planId;

    /** The purchase. */
    protected string $purchaseId;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->planId = A::id('plan');
        $this->purchaseId = A::id('purchase');
        $this->api->fallback('GET', '/api/v1/documents', 200, A::list([$this->agreementHolding('-1 year')]));
    }

    /**
     * An agreement as listDocuments answers a document that must be signed, holding memberships from a day some time from today, or
     * none.
     *
     * @param  ?string  $from  How far from today it holds them, as PHP reads a relative time; null where it holds none.
     * @return array<string, mixed>
     */
    protected function agreementHolding(?string $from): array
    {
        $day = $from === null ? null : \DateTimeImmutable::createFromInterface($this->app->make(ClockInterface::class)->now())->modify($from)->format('Y-m-d');

        return ['id' => A::id('liabilityWaiver'), 'etag' => '"ra6043a896fc333c7d68849e4d5ebec9a"', 'title' => 'Liability waiver', 'description' => '', 'version' => 1, 'bodyFormat' => 'markdown', 'changedAt' => A::MOMENT, 'audience' => null, 'inMenu' => false,
            'signing' => ['requiredFor' => ['membership'], 'holdsMembershipsFrom' => $day, 'signatureLifetimeDays' => null, 'holding' => true], 'retiredAt' => null, 'linkUrl' => null, 'yours' => ['mayChange' => false, 'mayPublish' => false, 'mayRetire' => false, 'mayDeleteVersions' => false, 'inAudience' => true]];
    }

    /**
     * A plan, as listPlans and readPlan answer it.
     *
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    protected function plan(array $fields = []): array
    {
        return ['id' => $this->planId, 'etag' => '"r64955fbe0c09dd7e3c193e68608ed7dd"', 'name' => 'Sample monthly plan', 'price' => ['amount' => 5000, 'currency' => 'USD'], 'term' => 'monthly',
            'peopleCovered' => 1, 'gracePeriodSeconds' => 864000, 'firstTermStartsAfterProgram' => null, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => null,
            'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT, 'areas' => [], 'hours' => [], ...$fields];
    }

    /**
     * An agreement a purchase asks.
     *
     * @param  string  $key  Its key.
     * @param  bool  $signed  Whether it is signed.
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    protected static function asked(string $key = 'liabilityWaiverxxxxxxx', bool $signed = false, string $name = 'Liability waiver'): array
    {
        return ['documentId' => $key, 'versionNumber' => 3, 'title' => $name, 'attendee' => 0, 'required' => true, 'signed' => $signed, 'guardianSigns' => false];
    }

    /**
     * A purchase of a membership, as readPurchase and the purchase's writes answer it.
     *
     * @param  string  $state  Where it stands.
     * @param  list<array<string, mixed>>  $agreements  The agreements it asks.
     * @param  int  $total  What it costs, in cents.
     * @param  array<string, mixed>  $fields  Fields in place of the defaults.
     * @return array<string, mixed>
     */
    protected function purchase(string $state = 'open', array $agreements = [], int $total = 5000, array $fields = []): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];

        return CreditAnswers::purchase([
            'id' => $this->purchaseId,
            'etag' => '"r91c94ef85ae2bafd0fe66e3d74f7ffcc"',
            'type' => 'membership',
            'state' => $state,
            'expiresAt' => A::MOMENT,
            'subject' => ['type' => 'plan', 'id' => $this->planId, 'etag' => '"r64955fbe0c09dd7e3c193e68608ed7dd"', 'name' => 'Sample monthly plan'],
            'quantity' => 1,
            'price' => ['lines' => [['type' => 'membershipTerm', 'forId' => $this->planId, 'words' => 'Sample monthly plan, first month', 'listPrice' => $money($total),
                'adjustments' => [], 'beforeTax' => $money($total), 'taxes' => [], 'total' => $money($total)]], 'beforeTax' => $money($total), 'tax' => $money(0), 'total' => $money($total)],
            'discountCodeApplied' => false, 'paymentUnderWay' => false,
            'savesMethod' => true,
            'checkoutUse' => 'recurringCharges',
            'agreements' => $agreements,
            'checkoutId' => null,
            'made' => $state === 'completed' ? [['type' => 'membership', 'id' => A::id('membership'), 'etag' => '"r24a29514181486d87cbae40681e62590"']] : [],
            'unfulfilledReason' => $state === 'unfulfilled' ? 'The plan was withdrawn while the payment went through.' : null,
            'refund' => null,
            'createdAt' => A::MOMENT,
            'completedAt' => $state === 'completed' ? A::MOMENT : null,
            'canceledAt' => $state === 'canceled' ? A::MOMENT : null,
            ...$fields,
        ]);
    }

    /**
     * Keep the purchase in this browser's session, as starting it keeps it.
     *
     * @param  bool  $onRecord  Whether it was started by a person signed in.
     * @param  ?string  $email  The email address typed; null for none.
     * @param  array<string, mixed>  $more  More of the session, beside it.
     */
    protected function keepPurchase(bool $onRecord = false, ?string $email = null, array $more = []): void
    {
        $this->withSession([PurchaseSessions::SESSION => [$this->purchaseId => (new KeptPurchase($this->purchaseId, self::PURCHASE_SECRET, $onRecord, $email, $this->planId))->toArray()], ...$more]);
    }

    /**
     * The purchase's own page.
     */
    protected function purchasePath(): string
    {
        return '/join/purchases/'.$this->purchaseId;
    }

    /**
     * The purchase, as the API's path names it.
     */
    protected function purchaseApi(): string
    {
        return '/api/v1/purchases/'.$this->purchaseId;
    }

    /**
     * Version 3 of the agreement, as readDocumentVersion answers it.
     *
     * @return array<string, mixed>
     */
    protected static function agreementText(): array
    {
        return A::agreementVersion('liabilityWaiver', 3, "You take part at your own <b>risk</b>.\n\nSign it at the foot.");
    }

    /**
     * Assert that the parts stand in the page in this order.
     *
     * @param  string  $html  The page.
     * @param  list<string>  $parts  What it holds, in order.
     */
    protected function assertInOrder(string $html, array $parts): void
    {
        $at = 0;
        foreach ($parts as $part) {
            $found = strpos($html, $part, $at);
            $this->assertNotFalse($found, 'The page holds, in order: '.$part);
            $at = $found + strlen($part);
        }
    }

    /**
     * The element of the page that a test id marks, from its opening tag to the end of the form in it.
     *
     * @param  string  $html  The page.
     * @param  string  $id  The test id.
     */
    protected function part(string $html, string $id): string
    {
        $start = strpos($html, 'data-testid="'.$id.'"');
        $this->assertNotFalse($start, 'The page holds '.$id.'.');
        $end = strpos($html, '</form>', $start);

        return substr($html, $start, $end === false ? null : $end - $start);
    }

    /**
     * Assert that a page of joining keeps the rules of every page: nothing kept along the way, no style
     * attribute or element, no inline script, and the forgery token in every form it sends.
     *
     * @param  string  $html  The page.
     */
    protected function assertPlainPage(string $html): void
    {
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'No style attribute.');
        $this->assertDoesNotMatchRegularExpression('/<style\b/i', $html, 'No style element.');
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'No inline script.');
        preg_match_all('/<form\b[^>]*method="post"[^>]*>(.*?)<\/form>/is', $html, $forms);
        foreach ($forms[1] as $form) {
            $this->assertStringContainsString('name="_token"', $form, 'Every form carries the forgery token.');
        }
    }
}
