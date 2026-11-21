{{--
    The page a link to manage an address's mailing lists opens
    (App\Http\Controllers\Public\Lists\ShowAddressSubscriptions): the address, and one form with a box for
    each list that concerns it, ticked for those it gets, saved by Save my choices; a list the old member
    system still keeps is shown and cannot be changed. Under it Leave every list, one press, which sends
    the address nothing more. Nothing of any person is shown. Where this browser holds no token for the
    address, or the API no longer takes it, it says to open the link from the email again.

    The card is a part of the page (ShowAddressSubscriptions::PART): Save my choices and Leave every list
    redraw it in place (public/assets/parts.js), with the refusal of either at its top in the server's
    words and what was done said as a notice. Nothing it draws is more than the page already shows.
--}}
@use('App\Http\Controllers\Public\Lists\ChangeAddressSubscriptions')
@use('App\Http\Controllers\Public\Lists\ShowAddressSubscriptions')
<x-layouts.public :title="ShowAddressSubscriptions::TITLE" width="reading">
    <x-page-header :title="ShowAddressSubscriptions::TITLE" />
    @include('admin.shared.done')
    <x-card title="What this address gets" id="addressListsTitle" testid="addressLists" part="{{ \App\Http\Controllers\Public\Lists\ShowAddressSubscriptions::PART }}">
        @if ($faults->refusalFor(ShowAddressSubscriptions::FORM) !== null)
            <div class="mb-3" data-testid="addressListsRefused"><x-refusal :refusal="$faults->refusalFor(ShowAddressSubscriptions::FORM)" /></div>
        @endif
        @if ($subscriptions === null)
            @if ($readRefusal !== null)
                <x-refusal :refusal="$readRefusal" />
            @endif
            <p class="mb-0" data-testid="addressListsOpenAgain">This page needs the link from one of our emails. Open that link again.</p>
        @else
            <p data-testid="addressListsAddress">For {{ $subscriptions->address }}.</p>
            @if ($subscriptions->unsubscribedFromEveryList)
                <p class="text-secondary" data-testid="addressListsLeftAll">This address left every list. Tick one to get it again.</p>
            @endif
            @if ($subscriptions->lists === [])
                <p class="mb-0" data-testid="addressListsNone">There are no lists for this address.</p>
            @else
                <form method="post" action="{{ route('lists.change', ['addressId' => $addressId], false) }}" data-mh-target="{{ \App\Http\Controllers\Public\Lists\ShowAddressSubscriptions::PART }}" data-testid="addressListsForm">
                    @csrf
                    @method('PUT')
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Public\Lists\ShowAddressSubscriptions::FORM, $subscriptions->etag)" />
                    <fieldset class="mb-3">
                        <legend class="form-label">Send this address</legend>
                        @foreach ($subscriptions->lists as $list)
                            <div class="form-check" data-testid="addressList">
                                <input class="form-check-input" type="checkbox" id="list-{{ $list->mailingListId }}" name="{{ ChangeAddressSubscriptions::LISTS_FIELD }}[]" value="{{ $list->mailingListId }}"
                                       @if ($list->subscribed) checked @endif @if (! $list->changeable) disabled @endif
                                       @if ($list->description !== '' || ! $list->changeable) aria-describedby="list-{{ $list->mailingListId }}-hint" @endif>
                                <label class="form-check-label" for="list-{{ $list->mailingListId }}">{{ $list->name }}</label>
                                @if (! $list->changeable && $list->subscribed)
                                    <input type="hidden" name="{{ ChangeAddressSubscriptions::LISTS_FIELD }}[]" value="{{ $list->mailingListId }}">
                                @endif
                                @if ($list->description !== '' || ! $list->changeable)
                                    <div class="form-hint" id="list-{{ $list->mailingListId }}-hint">
                                        {{ $list->description }}
                                        @if (! $list->changeable)
                                            Still kept in the old member system, so it cannot be changed here yet.
                                        @endif
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </fieldset>
                    <button type="submit" class="btn btn-primary">Save my choices</button>
                </form>
                <form method="post" action="{{ route('lists.change', ['addressId' => $addressId], false) }}" class="mt-3" data-mh-target="{{ \App\Http\Controllers\Public\Lists\ShowAddressSubscriptions::PART }}" data-testid="leaveAllForm">
                    @csrf
                    @method('PUT')
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Public\Lists\ShowAddressSubscriptions::FORM, $subscriptions->etag)" />
                    <input type="hidden" name="{{ ChangeAddressSubscriptions::LEAVE_ALL_FIELD }}" value="1">
                    <button type="submit" class="btn btn-outline-danger">Leave every list</button>
                </form>
            @endif
        @endif
    </x-card>
</x-layouts.public>
