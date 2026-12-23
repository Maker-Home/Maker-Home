<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Catalogue\Permission;
use App\Enums\Pricing\ClaimingOrderType;
use App\Http\Middleware\RequireIfMatch;
use App\Models\Pricing\DiscountRedemption;
use App\Models\Pricing\TaxClass;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\TaxTable;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Items\ItemsTestCase;

/**
 * The writes of pricing take their record's tag (API-26, PAY-17, PAY-66, PAY-67), the clock
 * stopped: a change of a discount code takes the code's, a change of a tax class takes the class's as the tax
 * table nests it, setting an item apart takes the item's, and putting a type of line in a class takes the tax
 * table's, which alone names a type. Each is refused without it and from a tag another's change moved past,
 * with nothing written and no audit entry, and taken from the current one, answering its record with its new
 * tag. A weak tag and `*` are refused as invalidArgument. How many uses a code has, worked out from its claims,
 * leaves its tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class PricingTagsTest extends ItemsTestCase
{
    /** What the admin who makes each write holds. */
    private const array ADMIN = [Permission::MoneyDiscountCodeCreate, Permission::MoneyDiscountCodeEdit, Permission::MoneyDiscountCodeClaimDelete, Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView, Permission::MoneyTaxClassEdit, Permission::MoneyTaxTableView, Permission::MembersItemEdit];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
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

    public function test_how_many_uses_a_code_has_is_worked_out_from_its_claims_and_leaves_its_tag(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $code = $this->pricing->shareCode();
        $read = '/api/v1/discountCodes/'.$code->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200)->assertJsonPath('uses', 0);
        $order = new ClaimingOrder(ClaimingOrderType::SessionRegistration, 'sampleOrder'.$this->ids->next()->value);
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
}
