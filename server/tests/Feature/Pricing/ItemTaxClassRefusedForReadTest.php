<?php

declare(strict_types=1);

namespace Tests\Feature\Pricing;

use App\Enums\Catalogue\Permission;
use App\Models\Items\Item;
use App\Services\Items\Items;
use App\Support\Items\ItemChange;
use Tests\Feature\Items\ItemsTestCase;

/**
 * A keeper of the tax table setting an extra item apart (docs/design.md SEC-10, PAY-67): the caller is judged
 * first, so an item not offered, to a keeper who may not manage every item, is refused for that permission
 * before the item is locked, and nothing is written; an id that names no item is answered not found to that
 * same keeper, who holds the operation's permission for every record; and one who manages every item sets it.
 */
final class ItemTaxClassRefusedForReadTest extends ItemsTestCase
{
    public function test_an_item_not_offered_is_refused_for_the_permission_that_shows_it_and_none_is_not_found(): void
    {
        $item = $this->items->item();
        $this->assertInstanceOf(Item::class, $this->app->make(Items::class)->change($item, new ItemChange(offered: false)));
        $class = $this->pricing->taxClass(taxed: false);
        [, $treasurer] = $this->signedIn([Permission::MoneyTaxClassEdit]);
        [, $manager] = $this->signedIn([Permission::MoneyTaxClassEdit, Permission::MembersItemEdit]);
        $entries = $this->auditEntries();

        $this->callOperationFromRead('PUT', "/api/v1/items/{$item->public_id}/taxClass", ['taxClassKey' => $class->key], $treasurer)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersItemEdit->value);
        $this->callOperationFromRead('PUT', '/api/v1/items/'.$this->unknownId()->value.'/taxClass', ['taxClassKey' => $class->key], $treasurer)
            ->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($entries, $this->auditEntries());
        $this->assertNull($this->stored(Item::class)->whereKey($item->id)->value('tax_class_key'));

        $this->callOperationFromRead('PUT', "/api/v1/items/{$item->public_id}/taxClass", ['taxClassKey' => $class->key], $manager)->assertStatus(200);
        $this->assertSame($class->key, $this->stored(Item::class)->whereKey($item->id)->value('tax_class_key'));
    }
}
