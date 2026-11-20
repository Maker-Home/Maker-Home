{{--
    What a person holds, on their page (App\Http\Controllers\Admin\People\ShowPerson, SVC-2, SVC-5, SVC-12):
    $holdings is the first page of listPersonRecurringItems, a refusal where it was refused, or null where the
    admin may not see holdings, which draws nothing. Each row names the item with a link to the holding, the
    unit, where it stands, its last paid day and what comes next; under the item, what it is included with, or
    that it is no longer included and until when it is kept (IncludedWords::adminLine). Assign item opens its form in a modal,
    and is drawn disabled, with the kit's sentence, for a person who may not assign items ($mayGive). The card
    is a part of the person's page (personRecurring): the modal's save, which may charge the saved card of the
    person who pays and may ask the admin to confirm it is them, is sent once and closes into the card
    redrawn, with its sentence as the notice.
--}}
@use('App\Support\Admin\IncludedWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ItemWords')
@use('App\Support\Api\ShownRefusal')
@if ($holdings !== null)
    <section class="card" aria-labelledby="recurringItemsTitle" id="personRecurring" data-mh-part data-testid="recurringItems">
        <div class="card-header">
            <h2 class="card-title" id="recurringItemsTitle">Recurring</h2>
            <div class="card-actions">
                <x-permitted-action :when="$mayGive" label="Assign item" testid="giveItem">
                    <a class="btn btn-outline-primary" href="{{ route('admin.people.items.create', ['personId' => $personId]) }}" data-mh-modal data-mh-target="personRecurring" data-testid="giveItem">Assign item</a>
                </x-permitted-action>
            </div>
        </div>
        @if ($holdings instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$holdings" /></div>
        @elseif ($holdings->items === [])
            <x-empty testid="noRecurringItems">Nothing recurring, now or before.</x-empty>
        @else
            <x-table label="Recurring" :headings="['Item', 'Unit', 'Status', 'Paid through', 'Next']">
                @foreach ($holdings->items as $holding)
                    <tr data-testid="personHolding">
                        <td>
                            <a href="{{ route('admin.store.recurring', ['recurringItemId' => $holding->id]) }}">{{ $holding->item->name }}</a>
                            @if (IncludedWords::adminLine($holding) !== null)
                                <div class="text-secondary small" data-testid="holdingIncluded">{{ IncludedWords::adminLine($holding) }}</div>
                            @endif
                        </td>
                        <td>{{ $holding->unit !== null ? ItemWords::unit($holding->unit) : '—' }}</td>
                        <td><span class="badge {{ ItemWords::stateBadge($holding->state) }}">{{ ItemWords::state($holding->state) }}</span></td>
                        <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                        <td>{{ ItemWords::next($holding) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </section>
@endif
