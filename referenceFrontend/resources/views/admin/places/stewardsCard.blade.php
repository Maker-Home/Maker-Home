{{--
    An area's Stewards card on its page (App\Http\Controllers\Admin\Places\ShowPlace, ACC-29, PRM-5), the part
    #placeStewards, which its Add and Remove redraw. $stewardRoles (App\Services\Admin\AreaStewardRoles) holds
    the holdings that count now of roles given limited to $place, by person and role, each a row with the
    steward's name, a link to their page, the role, and Remove, which ends that holding behind its "are you
    sure" (admin.areas.stewards.remove); and under the rows, for each role held here, what it lets a steward do
    in this area and every area inside it, in the words the Roles page gives a role ($stewardRoles['powers']),
    so no list of permissions is written twice. Where no role is held limited to this area the card says who
    looks after it, from $stewards (admin.places.stewards): the steward of an area above, or a system admin.
    Add steward in its head opens the page that finds a person and gives the role chosen limited to this
    area (admin.areas.stewards.find) in the modal. Add is drawn disabled with the kit's sentence where the
    person may not give roles (grantRole), and Remove where they may not end one (endRoleGrant). A deleted
    area offers neither. A refused Remove is drawn inside the card, in the server's words. Every address that
    comes back to the page keeps the list it was opened from ($kept).
--}}
@use('App\Http\Controllers\Admin\Places\RemoveAreaSteward')
@php
    $holdings = $stewardRoles['holdings'] ?? [];
    $rolesHere = [];
    foreach ($holdings as $holding) {
        $rolesHere[$holding->role->id] = $holding->role->name;
    }
@endphp
<x-card title="Stewards" id="placeStewardsTitle" part="placeStewards" flush testid="placeStewardsCard" :level="2">
    @unless ($place->retired)
        <x-slot:actions>
            <x-button small :href="route('admin.areas.stewards.find', ['placeId' => $place->id])" modal :target="\App\Http\Controllers\Admin\Places\ShowPlace::STEWARDS" testid="addSteward" operation="grantRole" also="listPeople">Add steward</x-button>
        </x-slot:actions>
    @endunless
    @if ($faults->refusalFor(RemoveAreaSteward::FORM) !== null)
        <div class="card-body pb-0" data-testid="stewardsRefused"><x-refusal :refusal="$faults->refusalFor(RemoveAreaSteward::FORM)" /></div>
    @endif
    @if ($holdings === [])
        <div class="card-body" data-testid="placeStewards">@include('admin.places.stewards', ['stewards' => $stewards])</div>
    @else
        <x-table label="Stewards" :headings="['Steward', 'Role', 'Actions']" :actions="true">
            @foreach ($holdings as $holding)
                <tr data-testid="steward">
                    <td><x-person-link :person="$holding->person" /></td>
                    <td>{{ $holding->role->name }}</td>
                    <td>
                        @unless ($place->retired)
                            <x-permitted-action operation="endRoleGrant" label="Remove" testid="removeSteward" small>
                                <x-confirm-action :id="'removeSteward'.$loop->index" testid="removeSteward" label="Remove" small :title="'Remove '.$holding->person->name.' as a steward?'" confirm="Remove" method="delete"
                                                  :action="route('admin.areas.stewards.remove', ['placeId' => $place->id, 'personId' => $holding->person->id, 'roleGrantId' => $holding->id, ...$kept])" :target="\App\Http\Controllers\Admin\Places\ShowPlace::STEWARDS">
                                    <p class="mb-0">Their {{ $holding->role->name }} role limited to {{ $place->name }} ends now. Any other role of theirs stays.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        @endunless
                    </td>
                </tr>
            @endforeach
        </x-table>
        <div class="card-body" data-testid="stewardPowers">
            @foreach ($rolesHere as $roleId => $roleName)
                <p @class(['text-secondary small', 'mb-0' => $loop->last, 'mb-1' => ! $loop->last]) data-testid="stewardPower">What {{ $roleName }} lets a steward do here and in every area inside it: {{ ($stewardRoles['powers'][$roleId] ?? '') === '' ? 'nothing in an area' : $stewardRoles['powers'][$roleId] }}.</p>
            @endforeach
        </div>
    @endif
</x-card>
