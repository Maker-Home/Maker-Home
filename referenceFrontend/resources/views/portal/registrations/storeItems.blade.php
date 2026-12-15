{{--
    Store items, on a registration (docs/design.md EVT-45, W-135): a link drawn as a button to the Store's page
    kept to the items its session's program lists (App\Http\Controllers\Portal\Store\ShowStore, the address's
    programId), drawn only where it lists an item. Given $programId and $itemIds, the session's `itemIds` as
    the server gives them, null or empty for none.
--}}
@if (($itemIds ?? []) !== [] && ($programId ?? '') !== '')
    <p class="mb-2"><x-button small :href="route('portal.store', [\App\Http\Controllers\Portal\Store\ShowStore::PROGRAM => $programId])" testid="storeItems">Store items</x-button></p>
@endif
