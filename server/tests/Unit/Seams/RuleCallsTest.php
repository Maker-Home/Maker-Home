<?php

declare(strict_types=1);

namespace Tests\Unit\Seams;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Contracts\Pricing\TaxRule;
use App\Contracts\Pricing\TaxVerdict;
use App\Enums\Ledger\InvoiceLineKind;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Memberships\Money;
use App\Support\Seams\RuleCalls;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\TestCase;

/**
 * A price rule or a tax rule is asked only through the one caller (docs/design.md INT-10, D103): its
 * answer passes through, and a rule that throws has denied the price, so it is never skipped.
 */
final class RuleCallsTest extends TestCase
{
    private MemoryLogger $log;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
    }

    public function test_a_rule_that_answers_is_passed_through(): void
    {
        $calls = $this->app->make(RuleCalls::class);
        $discount = new PriceAdjustment(new Money(-100, 'USD'), 'A sample code', 'sampleCodes');
        $tax = new LineTax('Sample tax', 75000, new Money(30, 'USD'));

        $priced = $calls->price(self::priceRule(static fn (): PriceVerdict => PriceVerdict::priced([$discount])), $this->item(), $this->request());
        $taxed = $calls->tax(self::taxRule(static fn (): TaxVerdict => TaxVerdict::taxed([$tax])), $this->item(), new Money(400, 'USD'), $this->request());

        $this->assertFalse($priced->isDenied());
        $this->assertSame([$discount], $priced->adjustments);
        $this->assertFalse($taxed->isDenied());
        $this->assertSame([$tax], $taxed->taxes);
        $this->assertSame([], $this->log->entries());
    }

    public function test_a_rule_that_denies_is_a_denial(): void
    {
        $verdict = $this->app->make(RuleCalls::class)->price(self::priceRule(static fn (): PriceVerdict => PriceVerdict::denied('Sample denial.')), $this->item(), $this->request());

        $this->assertTrue($verdict->isDenied());
        $this->assertSame('Sample denial.', $verdict->denial);
    }

    public function test_a_price_rule_or_a_tax_rule_that_throws_has_denied_the_price_and_its_fault_is_logged(): void
    {
        $calls = $this->app->make(RuleCalls::class);
        $throws = static fn (): never => throw new \RuntimeException('The sample rule broke on a secret value.');

        $priced = $calls->price(self::priceRule($throws), $this->item(), $this->request());
        $taxed = $calls->tax(self::taxRule($throws), $this->item(), new Money(500, 'USD'), $this->request());

        $this->assertTrue($priced->isDenied());
        $this->assertSame([], $priced->adjustments);
        $this->assertTrue($taxed->isDenied());
        $this->assertSame([], $taxed->taxes);
        $this->assertStringNotContainsString('secret', (string) $priced->denial, 'What a rule threw stays in the log.');
        $warnings = array_values(array_filter($this->log->entries(), static fn (array $entry): bool => $entry['level'] === 'warning'));
        $this->assertCount(2, $warnings);
        $this->assertSame('samplePriceRule', $warnings[0]['context']['rule'] ?? null);
        $this->assertSame(\RuntimeException::class, $warnings[0]['context']['fault'] ?? null);
    }

    /**
     * A thing to bill.
     */
    private function item(): DueItem
    {
        return new DueItem(InvoiceLineKind::Fee, 'sampleFee', 'A sample fee', new Money(500, 'USD'));
    }

    /**
     * A request for the thing to bill, on today's date.
     */
    private function request(): PriceRequest
    {
        return new PriceRequest([$this->item()], now()->toDateString());
    }

    /**
     * A price rule that answers what a closure answers.
     *
     * @param  \Closure(): PriceVerdict  $answer  Its answer, or what it throws.
     */
    private static function priceRule(\Closure $answer): PriceRule
    {
        return new readonly class($answer) implements PriceRule
        {
            /**
             * @param  \Closure(): PriceVerdict  $answer  Its answer.
             */
            public function __construct(private \Closure $answer) {}

            /**
             * Its name.
             */
            #[\Override]
            public function name(): string
            {
                return 'samplePriceRule';
            }

            /**
             * Its answer.
             *
             * @param  DueItem  $item  The line.
             * @param  PriceRequest  $request  The request.
             */
            #[\Override]
            public function adjust(DueItem $item, PriceRequest $request): PriceVerdict
            {
                return ($this->answer)();
            }
        };
    }

    /**
     * A tax rule that answers what a closure answers.
     *
     * @param  \Closure(): TaxVerdict  $answer  Its answer, or what it throws.
     */
    private static function taxRule(\Closure $answer): TaxRule
    {
        return new readonly class($answer) implements TaxRule
        {
            /**
             * @param  \Closure(): TaxVerdict  $answer  Its answer.
             */
            public function __construct(private \Closure $answer) {}

            /**
             * Its name.
             */
            #[\Override]
            public function name(): string
            {
                return 'sampleTaxRule';
            }

            /**
             * Its answer.
             *
             * @param  DueItem  $item  The line.
             * @param  Money  $beforeTax  What is taxed.
             * @param  PriceRequest  $request  The request.
             */
            #[\Override]
            public function tax(DueItem $item, Money $beforeTax, PriceRequest $request): TaxVerdict
            {
                return ($this->answer)();
            }
        };
    }
}
