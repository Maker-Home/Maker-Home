{{--
    The Access cards card of a person's Access tab (ACC-4, ACC-18): each access card bound to the person,
    unbound ones among them, with its name, when it was bound and by whom, and whether it is current or
    when it was unbound. No number of a card is shown. $accessCards is the page of listAccessCards, ten at
    a time with the pager in the foot, a ShownRefusal where it was refused, or null where the caller may
    not see access cards, which draws no card. Bind a card, in the header, opens the form that binds one in
    a modal, and a current card's row has Replace, the same form for a card in its place; each is drawn
    disabled, with words that say why, for a caller who may not bind cards ($mayBind). A current card's
    row has Unbind, behind an "are you sure", drawn disabled for a caller who may not unbind cards
    ($mayUnbind), with its refusal beside it. The card is the part personAccessCards, drawn empty where
    there is no card, which Bind a card, Replace and Unbind redraw in place (ShowPersonAccess::CARDS); the
    pager redraws both paged cards (ShowPersonAccess::PAGED).
--}}
@use('App\Http\Controllers\Admin\People\ShowBindAccessCard')
@use('App\Http\Controllers\Admin\People\ShowPersonAccess')
@use('App\Support\Api\ShownRefusal')
@if ($accessCards !== null)
    <section id="personAccessCards" data-mh-part class="card" aria-labelledby="accessCardsTitle" data-testid="accessCards">
        <div class="card-header">
            <h2 class="card-title" id="accessCardsTitle">Access cards</h2>
            @if (! $accessCards instanceof ShownRefusal)
                <div class="card-actions">
                    <x-permitted-action :when="$mayBind" label="Bind a card" testid="bindAccessCard" small :words="ShowBindAccessCard::NO_PERMISSION">
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.accessCards.new', ['personId' => $person->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPersonAccess::CARDS }}" data-testid="bindAccessCard">Bind a card</a>
                    </x-permitted-action>
                </div>
            @endif
        </div>
        @if ($accessCards instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$accessCards" /></div>
        @elseif ($accessCards->items === [])
            <x-empty testid="noAccessCards">No access cards.</x-empty>
        @else
            <x-table label="Access cards" :headings="['Name', 'Assigned', 'Assigned by', 'Status', '']" actions>
                @foreach ($accessCards->items as $card)
                    <tr data-testid="accessCard">
                        <td>{{ $card->name }}</td>
                        <td><x-moment :at="$card->assignedAt" /></td>
                        <td>
                            @if ($card->assignedBy !== null)
                                <a href="{{ route('admin.people.show', ['personId' => $card->assignedBy->id]) }}">{{ $card->assignedBy->name }}</a>
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            @if ($card->unassignedAt === null)
                                <span class="badge bg-success-lt">Current</span>
                            @else
                                Unbound <x-moment :at="$card->unassignedAt" />
                            @endif
                        </td>
                        <td>
                            @if ($card->unassignedAt === null)
                                <x-permitted-action :when="$mayBind" label="Replace" testid="replaceAccessCard" small :words="ShowBindAccessCard::NO_PERMISSION">
                                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.accessCards.replacement', ['personId' => $person->id, 'accessCardId' => $card->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\People\ShowPersonAccess::CARDS }}" data-testid="replaceAccessCard">Replace</a>
                                </x-permitted-action>
                                <x-permitted-action :when="$mayUnbind" label="Unbind" testid="unbindAccessCard" small>
                                    <x-confirm-action :id="'unbind-'.$card->id" testid="unbindAccessCard" label="Unbind" confirm="Unbind" small level="3"
                                                      :title="'Unbind '.$card->name.'?'"
                                                      :action="route('admin.people.accessCards.unassign', ['personId' => $person->id, 'accessCardId' => $card->id])"
                                                      :target="\App\Http\Controllers\Admin\People\ShowPersonAccess::CARDS">
                                        <p class="mb-0">It stops opening doors and machines now.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            @endif
                            @include('admin.shared.formRefusal', ['form' => ShowPersonAccess::formFor($card->id)])
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if (! $accessCards instanceof ShownRefusal)
            <x-admin.pager :target="\App\Http\Controllers\Admin\People\ShowPersonAccess::PAGED" footer :cursor="$accessCards->nextCursor" :name="ShowPersonAccess::CARDS_CURSOR"
                           :filters="[ShowPersonAccess::CARDS_CURSOR, ShowPersonAccess::PHONES_CURSOR]" label="Pages of the access cards" />
        @endif
    </section>
@else
    <div id="personAccessCards" data-mh-part></div>
@endif
