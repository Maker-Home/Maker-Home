<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\People\Person;
use App\Models\Pricing\TaxClass;
use App\Services\Billing\BillingAccounts;
use App\Services\Pricing\TaxTable;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\PricingFixture;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * The next charge's taxes by name (docs/design.md PAY-32, PAY-68): each line of it names its taxes, in
 * the order the line keeps them, and the charge names each tax of its lines once with its amounts added
 * up. Both are read from the figures the one tax amount of a line and of the charge are, so they add up to
 * them, for a charge with no tax, one and two, and for one tax name at two rates on two lines. They are given to whoever is given the account, the payer
 * and an admin who may view accounts, and to nobody else. The types of line a test puts in a class are
 * put back where they were.
 */
final class NextChargeTaxesTest extends BillingTestCase
{
    private PricingFixture $pricing;

    /** @var array<string, ?TaxClass> The class of each type of line before the test, by the type's value. */
    private array $typeClasses = [];

    /** The billing day the test runs on, once it is set. */
    private ?string $today = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PricingFixture::class);
        $this->pricing = $this->app->make(PricingFixture::class);
        $this->typeClasses = $this->app->make(TaxTable::class)->typeClasses();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $table = $this->app->make(TaxTable::class);
        foreach ([InvoiceLineType::MembershipTerm, InvoiceLineType::ItemTerm] as $type) {
            $class = $this->typeClasses[$type->value] ?? null;
            $this->assertNotInstanceOf(Refusal::class, $table->putTypeInClass($type, $class, $class?->taxed === true ? PricingFixture::ADVICE : null));
        }
        parent::tearDown();
    }

    public function test_a_charge_with_no_tax_names_none_on_it_or_its_lines(): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::MembershipTerm, null, null));
        [$payer, $as] = $this->payerWithMembership();

        $charge = $this->account($payer->public_id, $as)->json('nextCharge');

        $this->assertIsArray($charge);
        $this->assertSame([], $charge['taxes']);
        $this->assertSame(0, $charge['tax']['amount']);
        $this->assertSame([[]], array_column($charge['lines'], 'taxes'));
    }

    public function test_one_tax_is_named_on_the_line_and_the_charge_and_adds_up_to_their_tax(): void
    {
        $this->pricing->taxClass(['Sales tax' => 60000], [InvoiceLineType::MembershipTerm]);
        [$payer, $as] = $this->payerWithMembership();

        $charge = $this->account($payer->public_id, $as)->json('nextCharge');

        $this->assertIsArray($charge);
        $this->assertSame([['name' => 'Sales tax', 'amount' => ['amount' => 150, 'currency' => self::CURRENCY]]], ApiTestCase::withoutTags($charge['lines'][0]['taxes']));
        $this->assertSame([['name' => 'Sales tax', 'amount' => ['amount' => 150, 'currency' => self::CURRENCY]]], ApiTestCase::withoutTags($charge['taxes']));
        $this->assertAddsUp($charge);
    }

    public function test_two_taxes_on_two_lines_are_named_on_each_and_each_once_on_the_charge_added_up(): void
    {
        $totes = $this->totes();
        $this->app->forgetInstance(BillingAccounts::class);
        $this->pricing->taxClass(['State' => 60000, 'County' => 15000], [InvoiceLineType::MembershipTerm]);
        $this->pricing->taxClass(['State' => 60000], [InvoiceLineType::ItemTerm]);
        [$payer, $as] = $this->payerWithMembership();
        $due = MembershipTermDays::after($this->today(), 31);
        $totes->fallsDue($payer->public_id, $due, new DueItem(InvoiceLineType::ItemTerm, 'sampleTote', 'A tote, one month', new Money(700, self::CURRENCY), new LineTerm($due, $due)));

        $charge = $this->account($payer->public_id, $as)->json('nextCharge');

        $this->assertIsArray($charge);
        $this->assertSame([['County', 'State'], ['State']], array_map(static fn (array $line): array => array_column($line['taxes'], 'name'), $charge['lines']), 'Each line names its taxes in the order the table gives them.');
        $this->assertSame(['County', 'State'], array_column($charge['taxes'], 'name'), 'The charge names each in the order its lines first name it.');
        $this->assertSame($charge['lines'][0]['taxes'][0]['amount']['amount'], $charge['taxes'][0]['amount']['amount']);
        $this->assertSame(150 + 42, $charge['taxes'][1]['amount']['amount'], 'The same tax of every line is added up.');
        $this->assertAddsUp($charge);
    }

    public function test_one_tax_name_at_two_rates_on_two_lines_is_named_on_each_and_once_on_the_charge_added_up(): void
    {
        $totes = $this->totes();
        $this->app->forgetInstance(BillingAccounts::class);
        $this->pricing->taxClass(['State' => 60000], [InvoiceLineType::MembershipTerm]);
        $this->pricing->taxClass(['State' => 70000], [InvoiceLineType::ItemTerm]);
        [$payer, $as] = $this->payerWithMembership();
        $due = MembershipTermDays::after($this->today(), 31);
        $totes->fallsDue($payer->public_id, $due, new DueItem(InvoiceLineType::ItemTerm, 'sampleTote', 'A tote, one month', new Money(700, self::CURRENCY), new LineTerm($due, $due)));

        $charge = $this->account($payer->public_id, $as)->json('nextCharge');

        $this->assertIsArray($charge);
        $this->assertSame([[['State', 150]], [['State', 49]]], array_map(static fn (array $line): array => array_map(static fn (array $tax): array => [$tax['name'], $tax['amount']['amount']], $line['taxes']), $charge['lines']), 'Each line names its own entry at its own rate.');
        $this->assertSame([['name' => 'State', 'amount' => ['amount' => 150 + 49, 'currency' => self::CURRENCY]]], ApiTestCase::withoutTags($charge['taxes']), 'The charge names it once, its amounts added up.');
        $this->assertAddsUp($charge);
    }

    public function test_the_taxes_are_given_to_whoever_is_given_the_account_and_to_nobody_else(): void
    {
        $this->pricing->taxClass(['Sales tax' => 60000], [InvoiceLineType::MembershipTerm]);
        [$payer, $own] = $this->payerWithMembership();
        [, $admin] = $this->signedIn([Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MoneyAccountView]);
        [, $other] = $this->signedIn();

        $this->account($payer->public_id, $own)->assertJsonPath('nextCharge.taxes.0.name', 'Sales tax');
        $this->account($payer->public_id, $admin)->assertJsonPath('nextCharge.taxes.0.name', 'Sales tax')->assertJsonPath('nextCharge.lines.0.taxes.0.name', 'Sales tax');
        $refused = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/account', headers: $other)->assertStatus(403);
        $this->assertStringNotContainsString('Sales tax', (string) $refused->getContent());
    }

    /**
     * Whether the charge's taxes add up to its tax and each line's to the line's.
     *
     * @param  array<string, mixed>  $charge  The next charge as answered.
     */
    private function assertAddsUp(array $charge): void
    {
        $sum = static fn (mixed $taxes): int => array_sum(array_map(static fn (array $tax): int => (int) $tax['amount']['amount'], (array) $taxes));
        $this->assertIsArray($charge['tax']);
        $this->assertSame($charge['tax']['amount'], $sum($charge['taxes']), 'The charge\'s taxes add up to its tax.');
        foreach ((array) $charge['lines'] as $line) {
            $this->assertIsArray($line);
            $this->assertIsArray($line['tax']);
            $this->assertSame($line['tax']['amount'], $sum($line['taxes']), 'A line\'s taxes add up to its tax.');
        }
    }

    /**
     * A payer signed in, with a monthly membership paid through thirty days from today, so its next term
     * is the next charge.
     *
     * @return array{Person, array<string, string>}
     */
    private function payerWithMembership(): array
    {
        $this->app->forgetInstance(PriceQuotes::class);
        $today = $this->today();
        [$payer, $as] = $this->signedIn(person: $this->payer());
        $this->paidMembership($payer, $this->planOf(), MembershipTermDays::monthBefore($today), MembershipTermDays::after($today, 30));

        return [$payer, $as];
    }

    /**
     * Today, the billing day the test runs on, set once.
     */
    private function today(): string
    {
        return $this->today ??= $this->billingToday();
    }

    /**
     * Read an account.
     *
     * @param  string  $personId  The payer's public id.
     * @param  array<string, string>  $headers  The caller.
     * @return TestResponse<Response>
     */
    private function account(string $personId, array $headers): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$personId.'/account', headers: $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
    }
}
