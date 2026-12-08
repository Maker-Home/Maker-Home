{{--
    Add steward, from an area's Stewards card (App\Http\Controllers\Admin\Places\FindAreaSteward, ACC-29,
    PRM-5): a form's own page (<x-modal-page>), which the card's Add steward opens in a modal and which is a
    page of its own with script off. Its two fields: the Role, one of $roles, the roles that hold a permission a
    holding limited to an area can carry, each named with what it lets a steward do there in the Roles page's
    words ($powers, by the role's id); and the Person, the kit's combobox as a value of the form, whose source is
    this page, which finds people by the words of a name or an email address (listPeople). Add gives the person
    the role chosen limited to the area ({@see AddAreaSteward}), and is drawn disabled where the person may not
    give roles (giveRole). Where no role can be limited to an area the page says so and Add is drawn disabled.

    With script, the combobox asks this page by POST as a person types and picks a row into the form. With
    script off, Search opens this page with the whole form, which draws the form again with the role and the
    words kept and the people found ($found, a page of listPeople) under the box, each with Add, a button of
    the form that names them, in the part #stewardFound, which its pages redraw. A refused search is drawn in place of the rows, and a refused Add at the top,
    each in the server's words. $placeId is the area, named $areaName.
--}}
@use('App\Http\Controllers\Admin\Places\AddAreaSteward')
@use('App\Http\Controllers\Admin\Places\FindAreaSteward')
@use('App\Support\Search\TypedWords')
@php
    $form = AddAreaSteward::FORM;
    $again = $faults->form === $form;
    $chosen = (string) ($again ? old(AddAreaSteward::ROLE, '') : (request()->query(AddAreaSteward::ROLE) ?? (count($roles) === 1 ? $roles[0]->id : '')));
@endphp
<x-layouts.admin :title="FindAreaSteward::TITLE" width="reading">
    <x-modal-page operation="giveRole" :title="FindAreaSteward::TITLE" id="findSteward" testid="stewardAddForm" save="Add"
                  :back="route('admin.areas.show', ['placeId' => $placeId])" :action="route('admin.areas.stewards.add', ['placeId' => $placeId])"
                  :refusal="$faults->refusalFor($form)" :save-disabled="$roles === [] ? 'No role can be limited to an area yet.' : null">
        <x-slot:line>The role chosen is given limited to {{ $areaName }} and every area inside it.</x-slot:line>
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
                                <x-button small :name="AddAreaSteward::PICKED" :value="$person->id" :of="$person->displayName" :formaction="route('admin.areas.stewards.add', ['placeId' => $placeId])" data-mh-combobox-act testid="addThisSteward" operation="giveRole">Add</x-button>
                            </x-combobox.row>
                        @endforeach
                        @if ($found !== null)
                            <x-slot:pager><x-admin.pager target="stewardFound" :list="$found" :cursor="$found->nextCursor" :name="FindAreaSteward::CURSOR" :filters="[TypedWords::FIELD, AddAreaSteward::ROLE]" label="Pages of the people found" /></x-slot:pager>
                        @endif
                    </x-combobox.rows>
                @endif
            </div>
        @endif
    </x-modal-page>
</x-layouts.admin>
