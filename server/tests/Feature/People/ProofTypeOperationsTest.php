<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Enums\Catalogue\Permission;
use App\Models\People\ProofType;

/**
 * The operations of the types of proof for a lower price (docs/design.md MEM-23, OPS-9): an admin who names
 * types makes one, renames it and retires it; two types never share a name in any case; a retired type is
 * retired once, and listed apart by the filter. A caller without the permission makes none.
 */
final class ProofTypeOperationsTest extends ProofsTestCase
{
    public function test_an_admin_names_renames_and_retires_a_type_and_a_name_taken_in_any_case_is_refused(): void
    {
        $as = $this->signedIn($this->staff(self::NAMER));
        $name = 'Student ID '.$this->ids->next()->value;

        $made = $this->callOperation('POST', '/api/v1/proofTypes', ['name' => $name], [...$as, 'Idempotency-Key' => 'type-'.$this->ids->next()->value])
            ->assertStatus(201)->assertJsonPath('name', $name)->assertJsonPath('retiredAt', null);
        $this->callOperation('POST', '/api/v1/proofTypes', ['name' => strtoupper($name)], [...$as, 'Idempotency-Key' => 'type-'.$this->ids->next()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'nameTaken');
        $path = '/api/v1/proofTypes/'.$made->json('id');
        $this->callOperationFromRead('PATCH', $path, ['name' => $name.' renamed'], $as)->assertStatus(200)->assertJsonPath('name', $name.' renamed');
        $this->callOperationFromRead('DELETE', $path, null, $as)->assertStatus(200)->assertJsonPath('name', $name.' renamed');
        $this->callOperationFromRead('DELETE', $path, null, $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyRetired');

        $this->assertNotNull($this->stored(ProofType::class)->where('public_id', $made->json('id'))->sole()->retired_at);
    }

    public function test_the_list_filters_retired_types(): void
    {
        $offered = $this->proofType();
        $retired = $this->proofType();
        $as = $this->signedIn($this->staff(self::NAMER));
        $this->callOperationFromRead('DELETE', '/api/v1/proofTypes/'.$retired->public_id, null, $as)->assertStatus(200);

        $ids = static fn (mixed $items): array => array_column((array) $items, 'id');
        $this->assertContains($offered->public_id, $ids($this->callOperation('GET', '/api/v1/proofTypes?state=offered&limit=100', headers: $as)->assertStatus(200)->json('items')));
        $this->assertNotContains($retired->public_id, $ids($this->callOperation('GET', '/api/v1/proofTypes?state=offered&limit=100', headers: $as)->json('items')));
        $this->assertContains($retired->public_id, $ids($this->callOperation('GET', '/api/v1/proofTypes?state=retired&limit=100', headers: $as)->json('items')));
    }

    public function test_a_caller_without_the_permission_names_none(): void
    {
        $before = $this->stored(ProofType::class)->count();

        $this->callOperation('POST', '/api/v1/proofTypes', ['name' => 'Educator ID'], [...$this->signedIn($this->staff([Permission::MembersProofTypeView])), 'Idempotency-Key' => 'type-'.$this->ids->next()->value])
            ->assertStatus(403)->assertJsonPath('error.permission', 'members.proofType.create');

        $this->assertSame($before, $this->stored(ProofType::class)->count());
    }
}
