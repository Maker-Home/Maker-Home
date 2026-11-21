{{--
    The card Offered to you, first on the member's Store (docs/design.md SVC-10,
    App\Http\Controllers\Portal\Store\ShowStore), inside its part ShowStore::OFFERS, which is drawn empty
    where nothing is offered, so No thanks can redraw it: a row for each entry the server says holds a unit
    offered to the person ($offers['entries']), "A unit of {item} is held for you until {when}.", with
    Buy it, a link to the item's page, where its prices lead to the page that buys it, and No thanks
    behind an "are you sure", sent to App\Http\Controllers\Portal\Store\LeaveItemWaitlist, naming the
    Store, its entry and that it turns the unit down, with a key of its own ($offers['keys']) and the
    entry's version tag as the list read it, but the one refused carries what the kit keeps for it
    (App\Support\Admin\RecordTags). No thanks
    acts in place (public/assets/parts.js) and redraws the part. Its refusal is drawn in the row of the
    entry it was about ($offers['refusedFor']), or at the top of the part where that row is gone.
--}}
@use('App\Http\Controllers\Portal\Store\LeaveItemWaitlist')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\StoreWords')
@php
    $inRow = $offers['refused'] !== null && in_array($offers['refusedFor'], array_map(static fn (\App\ApiClient\ItemWaitlistEntry $entry): string => $entry->id, $offers['entries']), true);
@endphp
<div id="storeOffers" data-mh-part data-testid="storeOffers">
    @if ($offers['refused'] !== null && ! $inRow)
        <x-refusal :refusal="$offers['refused']" />
    @endif
    @if ($offers['entries'] !== [])
        <x-card :title="StoreWords::OFFERED_TO_YOU" id="offeredTitle" testid="storeOffersCard" class="mb-3" flush>
            <ul class="list-group list-group-flush">
                @foreach ($offers['entries'] as $entry)
                    <li class="list-group-item" data-testid="storeOffer">
                        <p class="mb-2">{{ StoreWords::heldOf($entry) }} <x-moment :at="$entry->offerExpiresAt" />.</p>
                        <div class="d-flex flex-wrap gap-2">
                            <a class="btn btn-primary" href="{{ route('portal.store.item', ['itemId' => $entry->item->id]) }}" data-testid="storeOfferItem">{{ StoreWords::BUY_IT }}</a>
                            <x-confirm-action :id="'noThanks'.$entry->id" testid="storeNoThanks" :label="StoreWords::NO_THANKS" :title="StoreWords::NO_THANKS_TITLE" :confirm="StoreWords::NO_THANKS"
                                              tone="secondary" method="delete" :target="\App\Http\Controllers\Portal\Store\ShowStore::OFFERS"
                                              :action="route('portal.store.leaveWaitlist', ['itemWaitlistEntryId' => $entry->id])"
                                              :etag="$offers['refusedFor'] === $entry->id ? \App\Support\Admin\RecordTags::forForm(request(), LeaveItemWaitlist::FORM, $entry->etag) : $entry->etag">
                                <x-slot:fields>
                                    <input type="hidden" name="{{ LeaveItemWaitlist::FROM }}" value="{{ LeaveItemWaitlist::STORE }}">
                                    <input type="hidden" name="{{ LeaveItemWaitlist::ENTRY }}" value="{{ $entry->id }}">
                                    <input type="hidden" name="{{ LeaveItemWaitlist::TURNED_DOWN }}" value="1">
                                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $offers['keys'][$entry->id] }}">
                                </x-slot:fields>
                                <p class="mb-0">{{ StoreWords::NO_THANKS_WARNING }}</p>
                            </x-confirm-action>
                        </div>
                        @if ($inRow && $offers['refusedFor'] === $entry->id)
                            <div class="mt-2" data-testid="storeOfferRefused"><x-refusal :refusal="$offers['refused']" /></div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </x-card>
    @endif
</div>
