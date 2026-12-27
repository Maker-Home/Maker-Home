<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Pricing\TaxClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;

/**
 * The operations on the tax table: readTaxTable under the permission to view it, and setTaxClass,
 * setLineTypeTaxClass and addTaxRate under the treasurer's permission to manage it, each with a reauthentication
 * (PAY-65 to PAY-67, PAY-72).
 */
final class TaxTableOperationsTest extends PricingTestCase
{
    public function test_every_type_starts_in_no_class_and_the_classes_are_listed_with_their_rates(): void
    {
        $class = $this->pricing->taxClass(['State' => 60000, 'County' => 15000]);
        [, $as] = $this->signedIn([Permission::MoneyTaxTableView]);

        $response = $this->callOperation('GET', '/api/v1/taxTable', headers: $as)->assertStatus(200);

        $this->assertSame(['etag', 'lineTypes'], array_keys((array) $response->json()));
        $types = array_column((array) $response->json('lineTypes'), 'taxClassKey', 'lineType');
        $this->assertSame(array_map(static fn (InvoiceLineType $type): string => $type->value, InvoiceLineType::cases()), array_keys($types));
        $read = $this->listRowOf('/api/v1/taxClasses?limit=200', 'key', $class->key, $as);
        $this->assertIsArray($read);
        $this->assertSame([true, 'A sample accountant.'], [$read['taxed'], $read['advisedBy']]);
        $this->assertSame([['name' => 'County', 'rateMillionths' => 15000, 'startsOn' => $this->fixture->day(0)], ['name' => 'State', 'rateMillionths' => 60000, 'startsOn' => $this->fixture->day(0)]], ApiTestCase::withoutTags($read['taxes']));
        $this->callOperation('GET', '/api/v1/taxTable?type=fee', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
    }

    public function test_the_classes_are_listed_by_key_a_page_at_a_time_in_the_same_statements_however_many_and_only_to_a_reader_of_the_table(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyTaxTableView]);
        $this->pricing->taxClass(['State' => 60000]);
        $this->pricing->taxClass(['State' => 60000, 'County' => 15000]);

        $first = $this->callOperation('GET', '/api/v1/taxClasses?limit=1', headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $second = $this->callOperation('GET', '/api/v1/taxClasses?limit=1&cursor='.rawurlencode((string) $first->json('nextCursor')), headers: $as)->assertStatus(200)->assertJsonCount(1, 'items');
        $this->assertLessThan(0, strcmp((string) $first->json('items.0.key'), (string) $second->json('items.0.key')), 'By key.');
        $this->assertSame('no-store', $first->headers->get('Cache-Control'));
        $counts = [];
        foreach ([1, 2] as $size) {
            $this->callOperation('GET', '/api/v1/taxClasses?limit='.$size, headers: $as)->assertStatus(200);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->callOperation('GET', '/api/v1/taxClasses?limit='.$size, headers: $as)->assertStatus(200)->assertJsonCount($size, 'items');
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }
        $this->assertSame($counts[0], $counts[1], 'The rates of a page are read in one statement however many classes it holds.');
        [, $member] = $this->signedIn();
        $this->callOperation('GET', '/api/v1/taxClasses', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_class_is_made_by_its_key_switched_to_taxed_on_advice_and_audited_with_who_did_it(): void
    {
        [$treasurer, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $key = 'goods'.$this->ids->next()->value;

        $made = $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", ['name' => 'Goods', 'taxed' => false], $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))->assertStatus(200);
        $made->assertJsonPath('key', $key)->assertJsonPath('taxed', false)->assertJsonPath('advisedBy', null)->assertJsonPath('taxes', []);

        $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", ['name' => 'Goods', 'taxed' => true], $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['advisedBy']]]);
        $this->callOperationFromRead('POST', "/api/v1/taxClasses/{$key}/taxes", ['name' => 'Sales tax', 'rateMillionths' => 75000, 'startsOn' => $this->fixture->day(0)], $as)->assertStatus(201);
        $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", ['name' => 'Goods', 'taxed' => true, 'advisedBy' => 'The accountant, by letter.'], $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))
            ->assertStatus(200)->assertJsonPath('taxed', true)->assertJsonPath('advisedBy', 'The accountant, by letter.');

        $class = $this->stored(TaxClass::class)->where('key', $key)->sole();
        $entries = DB::table('audit_entries')->where('record_type', 'taxClass')->where('record_public_id', $class->public_id)->orderBy('id')->get()->all();
        $this->assertSame(['created', 'updated'], array_column($entries, 'action'));
        $this->assertSame([$treasurer->public_id, 'setTaxClass'], [$entries[1]->actor_person_id ?? null, $entries[1]->operation_id ?? null]);
    }

    public function test_an_undeclared_field_a_bad_key_and_a_number_sent_as_text_are_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $key = 'fields'.$this->ids->next()->value;

        $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", ['name' => 'Goods', 'taxed' => false, 'rate' => 5], $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['rate']]]);
        $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", ['name' => 'Goods', 'taxed' => 'false'], $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxed']]]);
        $this->callOperationFromRead('PUT', '/api/v1/taxClasses/Not-A-Key', ['name' => 'Goods', 'taxed' => false], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', '/api/v1/lineTypes/fee/taxClass', ['taxClassKey' => null, 'advice' => 'Typed under another name.'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['advice']]]);
        $this->callOperationFromRead('POST', '/api/v1/taxClasses/'.$this->pricing->taxClass(taxed: false)->key.'/taxes', ['name' => 'State', 'rateMillionths' => 60000, 'startsOn' => $this->fixture->day(0), 'endsOn' => $this->fixture->day(9)], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $this->assertSame(0, DB::table('tax_classes')->where('key', $key)->count());
    }

    public function test_a_type_is_put_in_a_class_and_back_in_none_and_an_unknown_class_or_type_is_refused(): void
    {
        $class = $this->pricing->taxClass(taxed: false);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);

        $placed = $this->callOperationFromRead('PUT', '/api/v1/lineTypes/classSeat/taxClass', ['taxClassKey' => $class->key], $as)->assertStatus(200);
        $this->assertSame($class->key, $this->answeredClass($placed, InvoiceLineType::ClassSeat), 'It answers the table, the type in its class.');
        $this->assertSame($class->key, $this->typeClass(InvoiceLineType::ClassSeat));

        $this->callOperationFromRead('PUT', '/api/v1/lineTypes/classSeat/taxClass', ['taxClassKey' => 'noSuchClass'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->callOperationFromRead('PUT', '/api/v1/lineTypes/noSuchType/taxClass', ['taxClassKey' => null], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PUT', '/api/v1/lineTypes/classSeat/taxClass', [], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);
        $this->assertSame($class->key, $this->typeClass(InvoiceLineType::ClassSeat));

        $this->assertNull($this->answeredClass($this->callOperationFromRead('PUT', '/api/v1/lineTypes/classSeat/taxClass', ['taxClassKey' => null], $as)->assertStatus(200), InvoiceLineType::ClassSeat));
        $this->assertNull($this->typeClass(InvoiceLineType::ClassSeat));
    }

    public function test_a_type_is_put_in_a_taxed_class_only_on_advice_which_its_audit_entry_carries(): void
    {
        $class = $this->pricing->taxClass(['Sales tax' => 75000]);
        [$treasurer, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $path = '/api/v1/lineTypes/membershipTerm/taxClass';
        $this->callOperationFromRead('PUT', $path, ['taxClassKey' => null], $as)->assertStatus(200);

        $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $class->key], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['advisedBy']]]);
        $this->assertNull($this->typeClass(InvoiceLineType::MembershipTerm));

        $placed = $this->callOperationFromRead('PUT', $path, ['taxClassKey' => $class->key, 'advisedBy' => 'The accountant, by letter.'], $as)->assertStatus(200);
        $this->assertSame($class->key, $this->answeredClass($placed, InvoiceLineType::MembershipTerm));
        $this->assertSame($class->key, $this->typeClass(InvoiceLineType::MembershipTerm));
        $row = DB::table('line_type_tax_classes')->where('line_type', 'membershipTerm')->first();
        $this->assertNotNull($row);
        $entry = DB::table('audit_entries')->where('record_type', 'lineTypeTaxClass')->where('record_public_id', $row->public_id)->orderByDesc('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$treasurer->public_id, 'setLineTypeTaxClass'], [$entry->actor_person_id, $entry->operation_id]);
        $fields = array_column((array) json_decode((string) $entry->changes, true, 512, JSON_THROW_ON_ERROR), 'after', 'field');
        $this->assertSame('The accountant, by letter.', $fields['advisedBy'] ?? null);
        $this->callOperationFromRead('PUT', $path, ['taxClassKey' => null], $as)->assertStatus(200);
    }

    public function test_a_class_switched_to_taxed_with_no_rate_is_refused_until_a_rate_is_added(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $key = 'norate'.$this->ids->next()->value;
        $taxed = ['name' => 'No rate', 'taxed' => true, 'advisedBy' => 'The accountant, by letter.'];

        $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", $taxed, $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))->assertStatus(422)->assertJsonPath('error.code', 'taxRateNeeded');
        $this->assertSame(0, DB::table('tax_classes')->where('key', $key)->count());
        $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", ['name' => 'No rate', 'taxed' => false], $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))->assertStatus(200);
        $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", $taxed, $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))->assertStatus(422)->assertJsonPath('error.code', 'taxRateNeeded');
        $this->assertFalse((bool) DB::table('tax_classes')->where('key', $key)->value('taxed'));

        $this->callOperationFromRead('POST', "/api/v1/taxClasses/{$key}/taxes", ['name' => 'State', 'rateMillionths' => 60000, 'startsOn' => $this->fixture->day(5)], $as)->assertStatus(201);
        $this->callOperation('PUT', "/api/v1/taxClasses/{$key}", $taxed, $this->withRowTagOf('/api/v1/taxClasses?limit=200', 'key', $key, $as))->assertStatus(200)->assertJsonPath('taxed', true);
    }

    public function test_a_rate_is_added_from_today_or_later_and_a_second_for_the_same_day_corrects_it(): void
    {
        $class = $this->pricing->taxClass(taxed: false);
        [$treasurer, $as] = $this->signedIn([Permission::MoneyTaxClassEdit, Permission::MoneyTaxTableView]);
        $path = "/api/v1/taxClasses/{$class->key}/taxes";

        $this->callOperationFromRead('POST', $path, ['name' => 'State', 'rateMillionths' => 60000, 'startsOn' => $this->fixture->day(2)], $as)
            ->assertStatus(201)->assertExactJson(['name' => 'State', 'rateMillionths' => 60000, 'startsOn' => $this->fixture->day(2)]);
        $this->callOperationFromRead('POST', $path, ['name' => 'State', 'rateMillionths' => 65000, 'startsOn' => $this->fixture->day(2)], $as)
            ->assertStatus(201)->assertExactJson(['name' => 'State', 'rateMillionths' => 65000, 'startsOn' => $this->fixture->day(2)]);
        $this->callOperationFromRead('POST', $path, ['name' => 'State', 'rateMillionths' => 65000, 'startsOn' => $this->fixture->day(-1)], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['startsOn']]]);
        $this->callOperationFromRead('POST', $path, ['name' => 'State', 'rateMillionths' => 1000001, 'startsOn' => $this->fixture->day(3)], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['rateMillionths']]]);
        $this->callOperationFromRead('POST', $path, ['name' => 'State', 'rateMillionths' => '60000', 'startsOn' => $this->fixture->day(3)], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['rateMillionths']]]);
        $this->callOperationFromRead('POST', '/api/v1/taxClasses/noSuchClass/taxes', ['name' => 'State', 'rateMillionths' => 60000, 'startsOn' => $this->fixture->day(3)], $as)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertSame([60000, 65000], DB::table('taxes')->where('tax_class_id', $class->id)->orderBy('id')->pluck('rate_millionths')->all());
        $read = $this->listRowOf('/api/v1/taxClasses?limit=200', 'key', $class->key, $as);
        $this->assertIsArray($read);
        $this->assertSame([['name' => 'State', 'rateMillionths' => 65000, 'startsOn' => $this->fixture->day(2)]], ApiTestCase::withoutTags($read['taxes']));
    }

    public function test_a_tax_name_with_space_at_an_end_or_differing_only_by_case_is_refused_naming_the_tax(): void
    {
        $class = $this->pricing->taxClass(['State' => 60000]);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $path = "/api/v1/taxClasses/{$class->key}/taxes";
        $day = $this->fixture->day(30);

        foreach (['State ', ' State', "State\n", "\tState"] as $spaced) {
            $this->callOperationFromRead('POST', $path, ['name' => $spaced, 'rateMillionths' => 65000, 'startsOn' => $day], $as)
                ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['name']]]);
        }
        $refused = $this->callOperationFromRead('POST', $path, ['name' => 'state', 'rateMillionths' => 65000, 'startsOn' => $day], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['name']]]);
        $this->assertStringContainsString("'State'", (string) $refused->json('error.fields.name'));
        $this->assertSame(['State'], DB::table('taxes')->where('tax_class_id', $class->id)->pluck('name')->all());

        $this->callOperationFromRead('POST', $path, ['name' => 'State', 'rateMillionths' => 65000, 'startsOn' => $day], $as)->assertStatus(201);
        $this->callOperationFromRead('POST', $path, ['name' => 'County', 'rateMillionths' => 15000, 'startsOn' => $day], $as)->assertStatus(201);
    }

    public function test_a_class_key_with_a_line_feed_after_it_is_refused_in_the_path_and_in_the_body(): void
    {
        $class = $this->pricing->taxClass(taxed: false);
        [, $as] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        $this->callOperationFromRead('PUT', '/api/v1/lineTypes/fee/taxClass', ['taxClassKey' => null], $as)->assertStatus(200);

        $this->callOperationFromRead('PUT', "/api/v1/taxClasses/{$class->key}%0A", ['name' => 'Twin', 'taxed' => false], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('POST', "/api/v1/taxClasses/{$class->key}%0A/taxes", ['name' => 'State', 'rateMillionths' => 60000, 'startsOn' => $this->fixture->day(0)], $as)->assertStatus(404);
        $this->callOperationFromRead('PUT', '/api/v1/lineTypes/fee/taxClass', ['taxClassKey' => "{$class->key}\n"], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['taxClassKey']]]);

        $this->assertSame(1, DB::table('tax_classes')->where('key', 'like', $class->key.'%')->count());
        $this->assertNull($this->typeClass(InvoiceLineType::Fee));
    }

    /**
     * The key of the class a type is in, as a write's answer of the table gives it.
     *
     * @param  TestResponse<Response>  $answer  The write's answer.
     * @param  InvoiceLineType  $type  The type.
     */
    private function answeredClass(TestResponse $answer, InvoiceLineType $type): ?string
    {
        $types = array_column((array) $answer->json('lineTypes'), 'taxClassKey', 'lineType');

        return $types[$type->value] ?? null;
    }

    /**
     * The key of the class a type is in, as the table reads it now.
     *
     * @phpstan-impure
     *
     * @param  InvoiceLineType  $type  The type.
     */
    private function typeClass(InvoiceLineType $type): ?string
    {
        [, $as] = $this->signedIn([Permission::MoneyTaxTableView]);
        $types = array_column((array) $this->callOperation('GET', '/api/v1/taxTable', headers: $as)->json('lineTypes'), 'taxClassKey', 'lineType');

        return $types[$type->value];
    }
}
