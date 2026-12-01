{{--
    The Access cards card of the Access section of a person's page (ACC-4, ACC-18): each access card assigned to the person,
    unassigned ones among them, with its name, when it was assigned and by whom, and whether it is current or
    when it was unassigned. No number of a card is shown. $accessCards is the page of listAccessCards, ten at
    a time with the pager in the foot, a ShownRefusal where it was refused, or null where the caller may
    not see access cards, which draws no card. Assign card, in the header, opens the form that assigns one in
    a modal, and a current card's row has Replace, the same form for a card in its place; each is drawn
    disabled, with words that say why, for a caller who may not assign cards (assignAccessCard). A current card's
    row has Unassign, behind an "are you sure", drawn disabled for a caller who may not unassign cards
    (unassignAccessCard), with its refusal beside it. The card is the part personAccessCards, drawn empty where
    there is no card, which Assign card, Replace and Unassign redraw in place (PersonAccessReader::CARDS); the
    pager redraws both paged cards (ShowPerson::PAGED).
--}}
@use('App\Http\Controllers\Admin\People\ShowAssignAccessCard')
@use('App\Http\Controllers\Admin\People\PersonAccessReader')
@use('App\Support\Api\ShownRefusal')
@if ($accessCards !== null)
    <section id="personAccessCards" data-mh-part class="card" aria-labelledby="accessCardsTitle" data-testid="accessCards">
        <div class="card-header">
            <h2 class="card-title" id="accessCardsTitle">Access cards</h2>
            @if (! $accessCards instanceof ShownRefusal)
                <div class="card-actions">
                    <x-permitted-action operation="assignAccessCard" label="Assign card" testid="assignAccessCard" small :words="ShowAssignAccessCard::NO_PERMISSION">
                        <x-button small :href="route('admin.people.accessCards.new', ['personId' => $person->id, ...($fromList ?? [])])" modal :target="\App\Http\Controllers\Admin\People\PersonAccessReader::CARDS" testid="assignAccessCard">Assign card</x-button>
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
                                <x-person-link :id="$card->assignedBy->id" :name="$card->assignedBy->name" />
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            @if ($card->unassignedAt === null)
                                <x-status tone="success">Current</x-status>
                            @else
                                Unassigned <x-moment :at="$card->unassignedAt" />
                            @endif
                        </td>
                        <td>
                            @if ($card->unassignedAt === null)
                                <x-permitted-action operation="assignAccessCard" label="Replace" testid="replaceAccessCard" small :words="ShowAssignAccessCard::NO_PERMISSION">
                                    <x-button small :href="route('admin.people.accessCards.replacement', ['personId' => $person->id, 'accessCardId' => $card->id, ...($fromList ?? [])])" modal :target="\App\Http\Controllers\Admin\People\PersonAccessReader::CARDS" testid="replaceAccessCard">Replace</x-button>
                                </x-permitted-action>
                                <x-permitted-action operation="unassignAccessCard" :relationships="$relationships" label="Unassign" testid="unassignAccessCard" small>
                                    <x-confirm-action :id="'unassign-'.$card->id" testid="unassignAccessCard" label="Unassign" confirm="Unassign" small level="3"
                                                      :title="'Unassign '.$card->name.'?'"
                                                      :action="route('admin.people.accessCards.unassign', ['personId' => $person->id, 'accessCardId' => $card->id, ...($fromList ?? [])])"
                                                      :target="\App\Http\Controllers\Admin\People\PersonAccessReader::CARDS">
                                        <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                        <p class="mb-0">It stops opening doors and machines now.</p>
                                    </x-confirm-action>
                                </x-permitted-action>
                            @endif
                            @include('admin.shared.formRefusal', ['form' => PersonAccessReader::formFor($card->id)])
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if (! $accessCards instanceof ShownRefusal)
            <x-admin.pager :target="\App\Http\Controllers\Admin\People\ShowPerson::PAGED" footer :list="$accessCards" :cursor="$accessCards->nextCursor" :name="PersonAccessReader::CARDS_CURSOR"
                           :filters="\App\Http\Controllers\Admin\People\ShowPerson::KEPT" label="Pages of the access cards" />
        @endif
    </section>
@else
    <div id="personAccessCards" data-mh-part></div>
@endif
