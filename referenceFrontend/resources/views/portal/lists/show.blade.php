{{--
    The person's mailing lists (App\Http\Controllers\Portal\MailingLists\ShowMailingLists): a table that
    stacks on a phone, one row for each list that concerns them, with what it is for, whether they get it,
    and one button that joins it or leaves it; a list the old member system still keeps says so and has
    no button. With no email address known to be theirs it says that nothing is sent and where to set one.
    The sentence that says what was done is drawn above the lists, and the API's refusal of a press inside
    the card, over them. Join and Leave act in place (public/assets/parts.js), redrawing the card, the part
    ShowMailingLists::LISTS.
--}}
@use('App\ApiClient\MailingListType')
@use('App\Http\Controllers\Portal\MailingLists\ChangeMailingList')
@use('App\Http\Controllers\Portal\MailingLists\ShowMailingLists')
<x-layouts.portal :title="ShowMailingLists::TITLE">
    <x-page-header :title="ShowMailingLists::TITLE">The emails sent to many people at once, and which of them you get.</x-page-header>
    @include('admin.shared.done')

    <x-card title="Your lists" id="listsTitle" part="yourLists" testid="mailingLists" flush>
        @if ($faults->refusalFor(ShowMailingLists::FORM) !== null)
            <div class="card-body pb-0" data-testid="mailingListRefused"><x-refusal :refusal="$faults->refusalFor(ShowMailingLists::FORM)" /></div>
        @endif
        @if ($refused !== null)
            <div class="card-body"><x-refusal :refusal="$refused" /></div>
        @elseif (! $subscriptions->addressKnown)
            <div class="card-body">
                <x-empty icon="inbox" testid="listsNoAddress">
                    We have no email address confirmed as yours, so no list is sent to you. Add one to your profile and confirm it from the email we send.
                    <x-slot:action><a class="btn btn-outline-primary btn-sm" href="{{ route('portal.profile') }}">Go to your profile</a></x-slot:action>
                </x-empty>
            </div>
        @elseif ($subscriptions->lists === [])
            <div class="card-body"><x-empty icon="inbox" testid="listsNone">There are no lists for you to join.</x-empty></div>
        @else
            @if ($subscriptions->unsubscribedFromEveryList)
                <div class="card-body pb-0"><p class="text-secondary" data-testid="listsLeftAll">You left every list. Join one again to get it.</p></div>
            @endif
            <x-table :headings="['List', 'Description', 'You get it', 'Join or leave']" label="Mailing lists" actions>
                @foreach ($subscriptions->lists as $list)
                    <tr data-testid="mailingList">
                        <td>{{ $list->name }}</td>
                        <td>
                            {{ $list->description !== '' ? $list->description : '—' }}
                            @if ($list->type === MailingListType::Computed)
                                <span class="d-block form-hint">Sent to everyone it is for, unless they leave it.</span>
                            @endif
                        </td>
                        <td data-testid="mailingListSubscribed">{{ $list->subscribed ? 'Yes' : 'No' }}</td>
                        <td>
                            @if (! $list->changeable)
                                <span class="text-secondary" data-testid="mailingListElsewhere">Still kept in the old member system, so it cannot be changed here yet.</span>
                            @else
                                <form method="post" action="{{ route('portal.lists.change', ['mailingListId' => $list->mailingListId]) }}" data-testid="mailingListForm" data-mh-target="{{ \App\Http\Controllers\Portal\MailingLists\ShowMailingLists::LISTS }}">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="{{ ChangeMailingList::SUBSCRIBED_FIELD }}" value="{{ $list->subscribed ? '0' : '1' }}">
                                    <button type="submit" @class(['btn', 'btn-sm', 'btn-outline-danger' => $list->subscribed, 'btn-primary' => ! $list->subscribed])>{{ $list->subscribed ? 'Leave' : 'Join' }}<span class="visually-hidden"> {{ $list->name }}</span></button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
</x-layouts.portal>
