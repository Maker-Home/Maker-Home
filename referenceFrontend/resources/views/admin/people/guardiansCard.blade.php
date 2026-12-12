{{--
    The Guardians card of a person's page (ADM-2, AGE-8), on its Overview tab under the Affiliations card: each guardian on record for the person, with
    their email address and phone where the API answered them, and the people the person is a guardian of,
    drawn where the API answered both lists (of the profile class). Add guardian opens the search that
    finds one on the roll in a modal, for a caller who may add one (addGuardian), and
    each guardian's row has Remove, behind an "are you sure", for one who may manage guardians
    (removeGuardian). Each is drawn disabled for a caller without its permission. The card is the
    part personGuardians, drawn empty and hidden where there is no card, which Remove redraws in place
    with the Summary (ShowPerson::GUARDIANS), its refusal in the card, and a guardian added from the search redraws too.
--}}
@if ($person->guardians !== null && $person->guardianOf !== null)
    <section id="personGuardians" data-mh-part class="card" aria-labelledby="guardiansTitle" data-testid="guardians">
        <div class="card-header">
            <h2 class="card-title" id="guardiansTitle">Guardians</h2>
            <div class="card-actions"><x-button small :href="route('admin.people.guardians.find', ['personId' => $person->id, ...($fromList ?? [])])" modal :target="\App\Http\Controllers\Admin\People\ShowPerson::GUARDIANS" testid="addGuardian" operation="addGuardian" also="listPeople">Add guardian</x-button></div>
        </div>
        <div class="card-body">
            @include('admin.shared.formRefusal', ['form' => 'guardians'])
            @if ($person->guardians === [])
                <p @class(['mb-0' => $person->guardianOf === []]) data-testid="noGuardians">No guardian.</p>
            @else
                <ul class="list-unstyled">
                    @foreach ($person->guardians as $guardian)
                        <li class="d-flex flex-wrap align-items-center gap-2 mb-2" data-testid="guardian">
                            <x-person-link :id="$guardian->id" :name="$guardian->name" :href="$currentPerson->mayOpenPerson($guardian->id) ? route('admin.people.show', ['personId' => $guardian->id]) : false" />
                            @if ($guardian->email !== null)
                                <span class="text-secondary" data-testid="guardianEmail">{{ $guardian->email }}</span>
                            @endif
                            @if ($guardian->phone !== null)
                                <span class="text-secondary" data-testid="guardianPhone">{{ $guardian->phone }}</span>
                            @endif
                            <x-permitted-action operation="removeGuardian" label="Remove" testid="removeGuardian" small>
                                <x-confirm-action :id="'removeGuardian-'.$guardian->id" testid="removeGuardian" label="Remove" confirm="Remove" small level="3"
                                                  :title="'Remove '.$guardian->name.' as a guardian?'"
                                                  :action="route('admin.people.guardians.remove', ['personId' => $person->id, 'guardianPersonId' => $guardian->id, ...($fromList ?? [])])"
                                                  :target="\App\Http\Controllers\Admin\People\ShowPerson::GUARDIANS">
                                    <x-slot:fields>@foreach (($fromList ?? []) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                    <p class="mb-0">{{ $guardian->name }} is no longer {{ $person->displayName }}'s guardian.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($person->guardianOf !== [])
                <h3 class="h4">Guardian of</h3>
                <ul class="mb-0">
                    @foreach ($person->guardianOf as $child)
                        <li><x-person-link :person="$child" :href="$currentPerson->mayOpenPerson($child->id) ? route('admin.people.show', ['personId' => $child->id]) : false" /></li>
                    @endforeach
                </ul>
            @endif
        </div>
    </section>
@else
    <div id="personGuardians" data-mh-part hidden></div>
@endif
