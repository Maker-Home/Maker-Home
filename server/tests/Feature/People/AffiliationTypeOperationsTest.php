<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Models\People\AffiliationType;

/**
 * The operations of the affiliation types for a lower price: an admin who names types makes one, renames it and retires
 * it, and two types never share a name in any case (MEM-23, OPS-9).
 */
final class AffiliationTypeOperationsTest extends AffiliationsTestCase
{
    public function test_an_admin_names_renames_and_retires_a_type_and_a_name_taken_in_any_case_is_refused(): void
    {
        $as = $this->signedIn($this->staff(self::NAMER));
        $name = 'Student '.$this->ids->next()->value;

        $made = $this->callOperation('POST', '/api/v1/affiliationTypes', ['name' => $name], [...$as, 'Idempotency-Key' => 'type-'.self::idempotencyKey()])
            ->assertStatus(201)->assertJsonPath('name', $name)->assertJsonPath('retiredAt', null);
        $this->callOperation('POST', '/api/v1/affiliationTypes', ['name' => strtoupper($name)], [...$as, 'Idempotency-Key' => 'type-'.self::idempotencyKey()])
            ->assertStatus(409)->assertJsonPath('error.code', 'nameTaken');
        $path = '/api/v1/affiliationTypes/'.$made->json('id');
        $this->callOperationFromRead('PATCH', $path, ['name' => $name.' renamed'], $as)->assertStatus(200)->assertJsonPath('name', $name.' renamed');
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('name', $name.' renamed')->assertJsonPath('retiredAt', null);
        $this->callOperationFromRead('DELETE', $path, null, $as)->assertStatus(200)->assertJsonPath('name', $name.' renamed');
        $this->callOperationFromRead('DELETE', $path, null, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyRetired');

        $this->assertNotNull($this->stored(AffiliationType::class)->where('public_id', $made->json('id'))->sole()->retired_at);
    }

    public function test_the_list_filters_retired_types(): void
    {
        $offered = $this->affiliationType();
        $retired = $this->affiliationType();
        $as = $this->signedIn($this->staff(self::NAMER));
        $this->callOperationFromRead('DELETE', '/api/v1/affiliationTypes/'.$retired->public_id, null, $as)->assertStatus(200);

        $ids = static fn (mixed $items): array => array_column((array) $items, 'id');
        $this->assertContains($offered->public_id, $ids($this->callOperation('GET', '/api/v1/affiliationTypes?limit=100', headers: $as)->assertStatus(200)->json('items')));
        $this->assertNotContains($retired->public_id, $ids($this->callOperation('GET', '/api/v1/affiliationTypes?limit=100', headers: $as)->json('items')));
        $this->assertContains($retired->public_id, $ids($this->callOperation('GET', '/api/v1/affiliationTypes?retired=true&limit=100', headers: $as)->json('items')));
    }
}
