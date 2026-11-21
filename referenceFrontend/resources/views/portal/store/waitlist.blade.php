{{--
    The waitlist of a numbered item with no unit free (docs/design.md SVC-10), on the item's page
    (portal.store.item, App\Http\Controllers\Portal\Store\ShowStoreItem), inside its part
    ShowStoreItem::WAITLIST, for the signed-in person's entry that stands, as the server answers it
    ($waitlist['entry']):
    - none, or a read refused: Sold out, and Join the waitlist, a form that acts in place
      (App\Http\Controllers\Portal\Store\JoinItemWaitlist) with its idempotency key;
    - waiting: their place, and Leave the waitlist behind an "are you sure", since it cannot be undone;
    - offered: until when the unit is held, the buttons of its prices (portal.store.prices), each to the
      page that buys it, and No thanks behind an "are you sure", which passes the unit on.
    Leave and No thanks are sent to App\Http\Controllers\Portal\Store\LeaveItemWaitlist, each naming this
    page, its entry and which press it was, with a key of its own and the entry's version tag as it was
    read (App\Support\Admin\RecordTags). Each press redraws the part in place
    (public/assets/parts.js), at whose top the item's page draws a refusal of a press.
--}}
@use('App\Http\Controllers\Portal\Store\LeaveItemWaitlist')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\StoreWords')
@php
    $entry = $waitlist['entry'];
@endphp
@if ($entry === null)
    <p class="mb-2 fw-bold" data-testid="storeNoneFree">{{ StoreWords::SOLD_OUT }}</p>
    <form method="post" action="{{ route('portal.store.joinWaitlist', ['itemId' => $item->id]) }}" data-mh-target="{{ \App\Http\Controllers\Portal\Store\ShowStoreItem::WAITLIST }}" data-testid="storeJoinWaitlist">
        @csrf
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $waitlist['joinKey'] }}">
        <button type="submit" class="btn btn-primary">{{ StoreWords::JOIN_WAITLIST }}</button>
    </form>
@else
    @if (StoreWords::isOffered($entry))
        <p class="mb-2 fw-bold" data-testid="storeOffered">{{ StoreWords::HELD_UNTIL }} <x-moment :at="$entry->offerExpiresAt" />.</p>
        @include('portal.store.prices', ['item' => $item])
        <div class="mt-2">
            <x-confirm-action :id="'noThanks'.$entry->id" testid="storeNoThanks" :label="StoreWords::NO_THANKS" :title="StoreWords::NO_THANKS_TITLE" :confirm="StoreWords::NO_THANKS"
                              tone="secondary" method="delete" :target="\App\Http\Controllers\Portal\Store\ShowStoreItem::WAITLIST"
                              :action="route('portal.store.leaveWaitlist', ['itemWaitlistEntryId' => $entry->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), LeaveItemWaitlist::FORM, $entry->etag)">
                <x-slot:fields>
                    <input type="hidden" name="{{ LeaveItemWaitlist::FROM }}" value="{{ $item->id }}">
                    <input type="hidden" name="{{ LeaveItemWaitlist::ENTRY }}" value="{{ $entry->id }}">
                    <input type="hidden" name="{{ LeaveItemWaitlist::TURNED_DOWN }}" value="1">
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $waitlist['leaveKey'] }}">
                </x-slot:fields>
                <p class="mb-0">{{ StoreWords::NO_THANKS_WARNING }}</p>
            </x-confirm-action>
        </div>
    @else
        <p class="mb-2 fw-bold" data-testid="storePosition">{{ StoreWords::position($entry) }}</p>
        <x-confirm-action :id="'leaveWaitlist'.$entry->id" testid="storeLeaveWaitlist" :label="StoreWords::LEAVE_WAITLIST" :title="StoreWords::LEAVE_WAITLIST_TITLE" :confirm="StoreWords::LEAVE_WAITLIST"
                          tone="secondary" method="delete" :target="\App\Http\Controllers\Portal\Store\ShowStoreItem::WAITLIST"
                          :action="route('portal.store.leaveWaitlist', ['itemWaitlistEntryId' => $entry->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), LeaveItemWaitlist::FORM, $entry->etag)">
            <x-slot:fields>
                <input type="hidden" name="{{ LeaveItemWaitlist::FROM }}" value="{{ $item->id }}">
                <input type="hidden" name="{{ LeaveItemWaitlist::ENTRY }}" value="{{ $entry->id }}">
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $waitlist['leaveKey'] }}">
            </x-slot:fields>
            <p class="mb-0">{{ StoreWords::LEAVE_WAITLIST_WARNING }}</p>
        </x-confirm-action>
    @endif
@endif
