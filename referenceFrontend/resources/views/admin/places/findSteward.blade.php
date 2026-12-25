{{--
    Add steward, from an area's Stewards card, a form's own page: the Role and the Person, the kit's combobox
    that finds people by the words of a name or an email address (ACC-29, PRM-5). $placeId is the area, named
    $areaName; $roles the roles that hold a permission a holding limited to an area can carry, each named with
    what it lets a steward do there in the Roles page's words ($powers, by the role's id); $found the people
    found by a search with script off, a page of them, under the box in the part #stewardFound, which its pages
    redraw. Add gives the person the role chosen limited to the area, and is drawn disabled where the person may
    not give roles, or where no role can be limited to an area, which the page says. With script the combobox
    asks this page by POST as a person types and picks a row into the form; with script off Search draws the
    form again with the role and the words kept. A refused search is drawn in place of the rows and a refused
    Add at the top, each in the server's words. The form carries $idempotencyKey, so a second press of Add
    gives the role once.
--}}
@use('App\Http\Controllers\Admin\Places\AddAreaSteward')
@use('App\Http\Controllers\Admin\Places\FindAreaSteward')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Search\TypedWords')
@php
    $form = AddAreaSteward::FORM;
    $again = $faults->form === $form;
    $chosen = (string) ($again ? old(AddAreaSteward::ROLE, '') : (request()->query(AddAreaSteward::ROLE) ?? (count($roles) === 1 ? $roles[0]->id : '')));
@endphp
<x-layouts.admin :title="FindAreaSteward::TITLE" width="reading">
    <x-modal-page operation="grantRole" :title="FindAreaSteward::TITLE" id="findSteward" testid="stewardAddForm" save="Add"
                  :back="route('admin.areas.show', ['placeId' => $placeId])" :action="route('admin.areas.stewards.add', ['placeId' => $placeId])"
                  :refusal="$faults->refusalFor($form)" :save-disabled="$roles === [] ? 'No role can be limited to an area yet.' : null">
        <x-slot:line>The role chosen is given limited to {{ $areaName }} and every area inside it.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($roles === [])
            <p data-testid="noStewardRole">No role can be limited to an area yet. A system admin makes one on the Roles page.</p>
        @else
            <x-field :field="AddAreaSteward::ROLE" id="stewardRole" label="Role" type="select" required :error="$faults->fieldFor($form, AddAreaSteward::ROLE)" testid="stewardRole">
                <option value="" @selected($chosen === '') disabled>Choose a role</option>
                @foreach ($roles as $role)
                    <option value="{{ $role->id }}" @selected($chosen === $role->id)>{{ $role->name }}{{ ($powers[$role->id] ?? '') === '' ? '' : ': '.$powers[$role->id] }}</option>
                @endforeach
            </x-field>
            <x-combobox :source="route('admin.areas.stewards.find', ['placeId' => $placeId])" :value="AddAreaSteward::PERSON" :words="$words" label="Person" hint="Find them by name or email address." operation="listPeople"
                        :form="$form" :field="AddAreaSteward::PERSON" id="stewardPerson" testid="findPerson" />
            <div id="stewardFound" data-mh-part>
                @if ($found !== null || $refusal !== null)
                    <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found?->nextCursor !== null" testid="found">
                        @foreach ($found->items ?? [] as $person)
                            <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="false" testid="foundPerson">
                                <x-button small :name="AddAreaSteward::PICKED" :value="$person->id" :of="$person->displayName" :formaction="route('admin.areas.stewards.add', ['placeId' => $placeId])" data-mh-combobox-act testid="addThisSteward" operation="grantRole">Add</x-button>
                            </x-combobox.row>
                        @endforeach
                        @if ($found !== null)
                            <x-slot:pager><x-pager target="stewardFound" :list="$found" :cursor="$found->nextCursor" :name="FindAreaSteward::CURSOR" :filters="[TypedWords::FIELD, AddAreaSteward::ROLE]" label="Pages of the people found" /></x-slot:pager>
                        @endif
                    </x-combobox.rows>
                @endif
            </div>
        @endif
    </x-modal-page>
</x-layouts.admin>
