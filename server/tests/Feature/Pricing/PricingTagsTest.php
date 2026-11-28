<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\ClaimingOrderType;
use App\Http\Middleware\RequireIfMatch;
use App\Models\Items\Item;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\DiscountRedemption;
use App\Models\Pricing\TaxClass;
use App\Services\Items\Items;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\TaxTable;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Pricing\DiscountCodeChange;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Items\ItemsTestCase;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The writes of pricing take their record's tag (docs/design.md API-26, PAY-17, PAY-66, PAY-67), the clock
 * stopped: a change of a discount code takes the code's, a change of a tax class takes the class's as the tax
 * table nests it, setting an item apart takes the item's, and putting a type of line in a class takes the tax
 * table's, which alone names a type. Each is refused without it and from a tag another's change moved past,
 * with nothing written and no audit entry, and taken from the current one, answering its record with its new
 * tag. A weak tag and `*` are refused as malformed, and a personal token and an integration key are held to
 * it as a person is. How many uses a code has, worked out from its claims, leaves its tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PricingTagsTest extends ItemsTestCase
{
    use GuardedWrites;

    /** What the admin who makes each write holds. */
    private const array ADMIN = [Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete, Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView, Permission::MoneyTaxClassEdit, Permission::MoneyTaxTableView, Permission::MembersItemEdit];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_each_write_of_pricing_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_tax_class_is_changed_only_from_the_tag_it_carries_in_the_tax_table(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $class = $this->pricing->taxClass(taxed: false);
        $path = '/api/v1/taxClasses/'.$class->key;
        $stored = fn (): array => (array) DB::table('tax_classes')->where('key', $class->key)->first();

        $this->assertSame(428, $this->callOperation('PUT', $path, ['name' => 'Changed', 'taxed' => false], $as)->getStatusCode());
        $stale = $this->withTagFoundIn('/api/v1/taxTable', $class->key, $as, 'key');
        $this->assertArrayHasKey(RequireIfMatch::HEADER, $stale);
        $this->assertInstanceOf(TaxClass::class, $this->app->make(TaxTable::class)->setClass($class->key, 'Renamed meanwhile', false, null));
        $before = $stored();
        $entries = $this->auditEntries();

        $refused = $this->callOperation('PUT', $path, ['name' => 'Changed', 'taxed' => false], $stale);
        $this->assertSame([412, 'changedSinceRead'], [$refused->getStatusCode(), $refused->json('error.code')]);
        $this->assertSame([$before, $entries], [$stored(), $this->auditEntries()], 'Nothing is written.');

        $taken = $this->callOperation('PUT', $path, ['name' => 'Changed', 'taxed' => false], $this->withTagFoundIn('/api/v1/taxTable', $class->key, $as, 'key'))->assertStatus(200)->assertJsonPath('name', 'Changed');
        $this->assertSame($this->withTagFoundIn('/api/v1/taxTable', $class->key, $as, 'key')[RequireIfMatch::HEADER] ?? null, $taken->json('etag'), 'It answers the class with the tag the table now gives it.');
        $this->callOperation('PUT', '/api/v1/taxClasses/new'.bin2hex(random_bytes(3)), ['name' => 'New', 'taxed' => false], $as)->assertStatus(200);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertWeakAndAnyRefused($this->writes()['changeDiscountCode'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, KeyActorChecks::withFactor($this->app, $this->people));
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));

        $this->assertGuardedFor($this->writes()['changeDiscountCode'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['changeDiscountCode'], $key, 'An integration key');
    }

    public function test_how_many_uses_a_code_has_is_worked_out_from_its_claims_and_leaves_its_tag(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $code = $this->pricing->shareCode();
        $read = '/api/v1/discountCodes/'.$code->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('uses', 0);
        $order = new ClaimingOrder(ClaimingOrderType::EventRegistration, 'sampleOrder'.$this->ids->next()->value);
        $this->assertNotInstanceOf(Refusal::class, DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->claim($code->code, $this->people->person(), $order, $this->fixture->day(0))));

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertSame(1, $after->json('uses'), 'A claim is a use.');
        $this->assertSame($before->json('etag'), $after->json('etag'));
        $claim = $this->stored(DiscountRedemption::class)->where('discount_code_id', $code->id)->sole();
        DB::transaction(fn (): object => $this->app->make(DiscountRedemptions::class)->releaseClaim($claim));

        $released = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertSame(0, $released->json('uses'), 'A claim released is no use.');
        $this->assertSame($before->json('etag'), $released->json('etag'), 'A claim released leaves the code\'s tag, so a form of the code drawn before it is not refused for it.');
    }

    /**
     * Each guarded write of pricing that takes the tag of its read, on a record of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $untaxed = $this->pricing->taxClass(taxed: false);

        return [
            'changeDiscountCode' => [
                'record' => fn (): string => '/api/v1/discountCodes/'.$this->pricing->shareCode()->public_id,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['words' => 'Changed '.bin2hex(random_bytes(3))], $headers),
                'meanwhile' => function (string $read): void {
                    $code = $this->stored(DiscountCode::class)->where('public_id', basename($read))->firstOrFail();
                    $this->assertNotInstanceOf(Refusal::class, $this->app->make(DiscountCodes::class)->change($code, new DiscountCodeChange([], words: 'Renamed meanwhile')));
                },
                'stored' => static fn (string $read): array => (array) DB::table('discount_codes')->where('public_id', basename($read))->first(),
            ],
            'setItemTaxClass' => [
                'record' => fn (): string => '/api/v1/items/'.$this->items->item(yearly: 6000)->public_id,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/taxClass', ['taxClassKey' => null], $headers),
                'meanwhile' => function (string $read) use ($untaxed): void {
                    $item = $this->stored(Item::class)->where('public_id', basename($read))->firstOrFail();
                    $this->assertNotInstanceOf(Refusal::class, $this->app->make(Items::class)->setTaxClass($item, $untaxed->key, null));
                },
                'stored' => static fn (string $read): array => (array) DB::table('items')->where('public_id', basename($read))->first(),
            ],
            'setLineTypeTaxClass' => [
                'record' => static fn (): string => '/api/v1/taxTable',
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', '/api/v1/lineTypes/classSeat/taxClass', ['taxClassKey' => null], $headers),
                'meanwhile' => function () use ($untaxed): void {
                    $this->assertNotInstanceOf(Refusal::class, $this->app->make(TaxTable::class)->putTypeInClass(InvoiceLineType::Fee, $untaxed, null));
                },
                'stored' => static fn (): array => DB::table('line_type_tax_classes')->orderBy('line_type')->get()->map(static fn (object $row): array => (array) $row)->all(),
            ],
        ];
    }
}
