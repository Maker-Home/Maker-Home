{{--
    Store items, on a registration (docs/design.md EVT-45, W-135): a link drawn as a button to the Store's page
    kept to the items its event lists (App\Http\Controllers\Portal\Store\ShowStore, the address's eventId), drawn
    only where the event lists an item, a class its course's. Given $eventId and $itemIds, the event's
    `itemIds` as the server gives them, null or empty for none.
--}}
@if (($itemIds ?? []) !== [])
    <p class="mb-2"><x-button small :href="route('portal.store', [\App\Http\Controllers\Portal\Store\ShowStore::EVENT => $eventId])" testid="storeItems">Store items</x-button></p>
@endif
