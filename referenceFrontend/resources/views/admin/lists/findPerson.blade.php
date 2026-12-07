{{--
    Find a person, for a list's filter of a person (App\Http\Controllers\Admin\Lists\FindListPerson, ADM-1):
    a search of the roll, which the filter's pill on the list's bar opens in a modal. The box is the kit's
    combobox, Name or email, whose source is this page with the list's address ($from) and the filter's
    field ($field): as a person types it asks the page by POST and shows the rows it draws under the box.
    Each person found ($found, a page of listPeople, null before a search) is a row with their name, their
    email address where the API answers it, and Pick, a link to the list with the field set to them ($links,
    by the person's id). A refused search is drawn in place of the rows, in the server's words.

    It stays open in the modal while a search, or a page of the people found, is drawn in it
    (data-mh-modal-stays). With script, assets/listBar.js takes the press of Pick: it puts the person in the
    pill as its chosen radio, rewrites the pill's words and closes the modal, sending nothing, so the bar's
    one Apply sends it. With script off it is a page of its own, Search draws the rows under the box with
    their pages, Pick opens the list with the person set, and Cancel leads back to the list ($back).
--}}
@use('App\Http\Controllers\Admin\Lists\FindListPerson')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Search\TypedWords')
<x-layouts.admin :title="FindListPerson::TITLE" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindListPerson::TITLE }}" data-mh-modal-title-id="findListPersonTitle" aria-labelledby="findListPersonTitle" data-testid="findListPersonBody">
        <x-notices />
        <x-modal-header :title="FindListPerson::TITLE" id="findListPersonTitle" />
        <x-combobox :source="route('admin.listViews.people', [ListAddress::FIELD => $from, FindListPerson::FIELD => $field])" label="Name or email" :words="$words" operation="listPeople" id="find" testid="findPerson">
            <input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $from }}">
            <input type="hidden" name="{{ FindListPerson::FIELD }}" value="{{ $field }}">
        </x-combobox>
        <div id="findResults" data-mh-part>
            @if ($found !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found?->nextCursor !== null" testid="found">
                    @foreach ($found->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="false" testid="foundPerson">
                            <x-button small :href="$links[$person->id]" :of="$person->displayName" data-mh-person-pick data-mh-combobox-act :data-field="$field" :data-id="$person->id" :data-name="$person->displayName" testid="pickPerson">Pick</x-button>
                        </x-combobox.row>
                    @endforeach
                    @if ($found !== null)
                        <x-slot:pager><x-admin.pager target="findResults" :list="$found" :cursor="$found->nextCursor" :name="FindListPerson::CURSOR" :filters="[ListAddress::FIELD, FindListPerson::FIELD, TypedWords::FIELD]" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="$back" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
