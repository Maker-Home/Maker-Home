<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Catalogue\Permission;
use App\Enums\Items\ItemTakenBy;
use App\Models\Items\Item;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * An item that is not offered at its public read and its purchase (docs/design.md SEC-10, SVC-1, PAY-67): a
 * caller who may not manage items is refused naming `members.item.edit`, by the read and by buying it alike,
 * since buying asks the read's rule first. A caller who manages items reads it, and is answered that it is
 * not found where they buy it, as before. An id that names no item is not found to everyone. Who may be
 * given an item is a permission, so this part has its full set.
 */
final class ItemNotOfferedRefusedTest extends ItemsTestCase
{
    public function test_an_item_not_offered_is_refused_at_its_read_and_its_purchase_naming_the_permission(): void
    {
        $item = $this->withdrawn();
        [, $member] = $this->signedIn();

        foreach (['a visitor' => [], 'a member' => $member] as $who => $headers) {
            $bodies = [];
            foreach (['the read' => $this->callOperation('GET', '/api/v1/items/'.$item->public_id, headers: $headers), 'the purchase' => $this->buy($item->public_id, $headers)] as $call => $response) {
                $this->assertSame(403, $response->getStatusCode(), "{$who}, {$call}: ".$response->getContent());
                $response->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::MembersItemEdit->value);
                $bodies[] = json_encode($response->json('error'));
            }
            $this->assertCount(1, array_unique($bodies), "{$who}: the read and the purchase are refused in the same words.");
        }
    }

    public function test_a_caller_who_manages_items_reads_it_and_is_told_it_is_not_found_to_buy_and_an_unknown_id_is_not_found_to_all(): void
    {
        $item = $this->withdrawn();
        [, $manager] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);

        $this->callOperation('GET', '/api/v1/items/'.$item->public_id, headers: $manager)->assertStatus(200)->assertJsonPath('offered', false);
        $this->buy($item->public_id, $manager)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        foreach ([[], $manager] as $headers) {
            $this->callOperation('GET', '/api/v1/items/'.$this->unknownId()->value, headers: $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->buy($this->unknownId()->value, $headers)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
    }

    /**
     * An item anyone may take, bought once, then withdrawn from offer by an admin.
     */
    private function withdrawn(): Item
    {
        $item = $this->items->soldOnce(takenBy: ItemTakenBy::Anyone);
        [, $admin] = $this->signedIn([Permission::MembersItemCreate, Permission::MembersItemEdit]);
        $this->callOperationFromRead('PATCH', '/api/v1/items/'.$item->public_id, ['offered' => false], $admin)->assertStatus(200);

        return $item;
    }

    /**
     * Buy an item at a price, as a visitor or as the person signed in.
     *
     * @param  string  $itemId  The item's id.
     * @param  array<string, string>  $headers  Who asks; none for a visitor.
     * @return TestResponse<Response>
     */
    private function buy(string $itemId, array $headers): TestResponse
    {
        $tail = bin2hex(random_bytes(4));
        $body = ['itemPriceId' => $this->unknownId()->value, ...($headers === [] ? ['name' => "Sample Buyer {$tail}", 'email' => "buyer-{$tail}@example.org"] : [])];

        return $this->callOperation('POST', '/api/v1/items/'.$itemId.'/purchases', $body, [...$headers, 'Idempotency-Key' => 'buy-'.$this->unknownId()->value]);
    }
}
