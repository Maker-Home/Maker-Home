{{--
    The search an act on one person starts from (App\Http\Controllers\Admin\People\PersonSearch): Add guardian
    or Merge records ($title), for $person; or, with $person null, Find a person for the Guardian group of a
    new person's page (App\Http\Controllers\Admin\People\FindNewGuardian), whose act is Pick. The box is the
    kit's combobox, Name or email, whose source is the page's own route: as a person types it asks the page by
    POST and shows the rows it draws under the box. Each person found ($others, of $found, a page of
    listPeople, null before a search; the person themselves left out) is a row with their name, their email
    address where the API answers it, so two people of one name are told apart, and the act ($act): Add,
    which makes them the person's guardian, or Review, which opens the page that compares and merges the
    two records. A refused search is drawn in place of the rows, in the server's words, and a refused Add
    above them: Add sends the words with it, so the page drawn again after a refusal holds them.

    The person's page opens it in a modal that stays open while a search, or a page of the people found,
    is drawn in it (data-mh-modal-stays): Add closes it and redraws the Guardians card under it, and
    Review leaves it for the page that compares the two records. With script off it is a page of its
    own, Search draws the rows under the box with their pages, and Cancel leads back to the person.

    For a new person ($act FindNewGuardian::ACT) each person found has Pick, a link to New person with them
    as the guardian ($links, by the person's id), marked as a pick (data-mh-person-pick) for the group's field:
    with script public/assets/newPerson.js puts them in the group and closes the modal, sending nothing, and
    with script off the link opens New person with them in it. Cancel leads back to New person.
--}}
@use('App\Http\Controllers\Admin\People\CreatePerson')
@use('App\Http\Controllers\Admin\People\FindGuardian')
@use('App\Http\Controllers\Admin\People\FindNewGuardian')
@use('App\Http\Controllers\Admin\People\PersonSearch')
@use('App\Support\Admin\Lists\OpenedFrom')
@use('App\Support\Search\TypedWords')
@php($kept = OpenedFrom::keptOrSent(request()))
<x-layouts.admin :title="$title" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="personSearchTitle" aria-labelledby="personSearchTitle" data-testid="personSearchBody">
        <x-modal-header :title="$title" id="personSearchTitle">
            <p class="mh-modal__line">{{ $person !== null ? 'For '.$person->displayName.'.' : "The new person's guardian." }}</p>
        </x-modal-header>
        @if ($person === null)
            <x-combobox :source="route('admin.people.create.guardian', $kept)" label="Name or email" :words="$words" operation="listPeople" id="find" testid="findPerson">
                @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
            </x-combobox>
        @elseif ($act === FindGuardian::ACT)
            <x-combobox :source="route('admin.people.guardians.find', ['personId' => $person->id, ...$kept])" label="Name or email" :words="$words" operation="listPeople" id="find" testid="findPerson">
                @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
            </x-combobox>
        @else
            <x-combobox :source="route('admin.people.merges.find', ['personId' => $person->id, ...$kept])" label="Name or email" :words="$words" operation="listPeople" id="find" testid="findPerson">
                @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
            </x-combobox>
        @endif
        <div id="findResults" data-mh-part>
            @if ($found === null && $refusal === null)
                @include('admin.shared.formRefusal', ['form' => 'guardians', 'asNotice' => true])
            @else
                @include('admin.shared.formRefusal', ['form' => 'guardians'])
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found?->nextCursor !== null" testid="found">
                    @foreach ($others as $other)
                        @if ($act === FindNewGuardian::ACT)
                            <x-combobox.row :id="$other->id" :name="$other->displayName" :detail="$other->email" person :photo-url="$other->photoUrl" :href="false" testid="foundPerson">
                                <x-button small :href="$links[$other->id]" :of="$other->displayName" data-mh-person-pick data-mh-combobox-act :data-field="CreatePerson::GUARDIAN_FIELD" :data-id="$other->id" :data-name="$other->displayName" testid="pickPerson">Pick</x-button>
                            </x-combobox.row>
                        @elseif ($act === FindGuardian::ACT)
                            <x-combobox.row :id="$other->id" :name="$other->displayName" :detail="$other->email" person :photo-url="$other->photoUrl" testid="foundPerson">
                                <form method="post" action="{{ route('admin.people.guardians.add', ['personId' => $person->id, ...$kept]) }}" data-mh-target="findResults">
                                    @csrf
                                    @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                                    <input type="hidden" name="guardianPersonId" value="{{ $other->id }}">
                                    <input type="hidden" name="{{ TypedWords::FIELD }}" value="{{ $words }}">
                                    <x-button small :of="$other->displayName" data-mh-combobox-act testid="addGuardian">Add</x-button>
                                </form>
                            </x-combobox.row>
                        @else
                            <x-combobox.row :id="$other->id" :name="$other->displayName" :detail="$other->email" person :photo-url="$other->photoUrl" testid="foundPerson">
                                <x-button small :href="route('admin.people.merge', ['personId' => $person->id, 'mergedPersonId' => $other->id, ...$kept])" :of="$other->displayName" data-mh-combobox-act testid="reviewMerge">Review</x-button>
                            </x-combobox.row>
                        @endif
                    @endforeach
                    @if ($found !== null)
                        <x-slot:pager><x-admin.pager target="findResults" :list="$found" :cursor="$found->nextCursor" :name="PersonSearch::CURSOR" :filters="[TypedWords::FIELD, ...array_keys($kept)]" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="$person !== null ? route('admin.people.show', ['personId' => $person->id, ...$kept]) : route('admin.people.create')" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
