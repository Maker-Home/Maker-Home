{{--
    Finding the person an admin registers for a session (App\Http\Controllers\Admin\Sessions\FindRegistrant).
    The box is the kit's combobox, Name or email address, whose source is this page: as a person types it
    asks the page by POST and shows the rows it draws under the box. Each person found ($people, a page of
    listPeople, null before a search) is a row with their name, their email address where the API answers
    it, so two people of one name are told apart, and Register, which opens the form that registers them. A
    refused search is drawn in place of the rows, in the server's words. The session's page opens this page
    in a modal that stays open while a search, a page of the people found, or that form is drawn in it
    (data-mh-modal-stays); the form's save closes it and redraws the registrations on the page under it.
    With script off each is a page of its own, Search draws the rows under the box with their pages, and
    Cancel leads back to the session.
--}}
@use('App\Http\Controllers\Admin\Programs\ChangeProgram')
@php($kept = ChangeProgram::listOf(request()))
<x-layouts.admin title="Add a person" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="Add a person" data-mh-modal-title-id="findRegistrantTitle" aria-labelledby="findRegistrantTitle" data-testid="findRegistrantBody">
        <x-notices />
        <x-modal-header title="Add a person" id="findRegistrantTitle">
            <p class="mh-modal__line">Find the person first.</p>
        </x-modal-header>
        <x-combobox :source="route('admin.sessions.registrations.people', ['sessionId' => $sessionId, ...$kept])" label="Name or email address" :words="$words" operation="listPeople" id="search" testid="findPerson">
            @foreach ($kept as $keptField => $keptValue)
                <input type="hidden" name="{{ $keptField }}" value="{{ $keptValue }}">
            @endforeach
        </x-combobox>
        <div id="findResults" data-mh-part>
            @if ($people !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$people?->nextCursor !== null" testid="peopleFound">
                    @foreach ($people->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="false" testid="personFound">
                            <x-button small :href="route('admin.sessions.registrations.new', ['sessionId' => $sessionId, 'personId' => $person->id, ...$kept])" :of="$person->displayName" modal data-mh-page data-mh-combobox-act testid="registerPerson">Register</x-button>
                        </x-combobox.row>
                    @endforeach
                    @if ($people !== null)
                        <x-slot:pager><x-pager target="findResults" :list="$people" :cursor="$people->nextCursor" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="route('admin.sessions.show', ['sessionId' => $sessionId, ...$kept])" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
