{{--
    Finding the person to give a role to (PRM-7): a combobox that asks this page as a person types, each person
    found a row that leads to their roles, with their email address where the API answers it, so two people of
    one name are told apart. A refused search is drawn in place of the rows, in the server's words.
--}}
<x-layouts.admin title="Give a role" width="reading">
    <x-page-header title="Give a role" :back="route('admin.roles.index')" back-label="Roles">
        Find the person first.
    </x-page-header>
    <x-card title="Find the person" id="findTitle" class="mb-3">
        <x-combobox :source="route('admin.roles.people')" label="Name or email address" :words="$words" operation="listPeople" id="search" testid="findPerson" data-mh-target="findResults" />
        <div id="findResults" data-mh-part>
            @if ($people !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$people?->nextCursor !== null" testid="peopleFound">
                    @foreach ($people->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="route('admin.roles.person', ['personId' => $person->id])" testid="personFound" />
                    @endforeach
                    @if ($people !== null)
                        <x-slot:pager><x-pager target="findResults" :list="$people" :cursor="$people->nextCursor" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
    </x-card>
</x-layouts.admin>
