{{--
    Add an instructor, from a program's page (App\Http\Controllers\Admin\Programs\FindProgramInstructor,
    CERT-11): a search of the roll for the person to add to $program's instructors. The box is the kit's
    combobox, Name or email, whose source is this page: as a person types it asks the page by POST and
    shows the rows it draws under the box. Each person found ($found, a page of listPeople, null before a
    search) is a row with their name, their email address where the API answers it, and Add, a form that
    adds them and goes back to the program's page, carrying the words. A refused search is drawn in place of
    the rows, and a refused addition at the top, each in the server's words.

    The program's page opens it in a modal that stays open while a search, or a page of the people found,
    is drawn in it (data-mh-modal-stays); Add closes it and redraws the instructors on the page under it.
    With script off it is a page of its own, Search draws the rows under the box with their pages, and
    Cancel leads back to the program.
--}}
@use('App\Http\Controllers\Admin\Programs\FindProgramInstructor')
@use('App\Support\Search\TypedWords')
<x-layouts.admin :title="FindProgramInstructor::TITLE" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindProgramInstructor::TITLE }}" data-mh-modal-title-id="findInstructorTitle" aria-labelledby="findInstructorTitle" data-testid="findInstructorBody">
        <x-notices />
        <x-modal-header :title="FindProgramInstructor::TITLE" id="findInstructorTitle" />
        <x-combobox :source="route('admin.programs.instructors.find', ['programId' => $program->id])" label="Name or email" :words="$words" operation="listPeople" id="find" testid="findPerson" />
        <div id="findResults" data-mh-part>
            @if ($found !== null || $refusal !== null)
                <x-combobox.rows :words="$words" :refusal="$refusal" :more="$found?->nextCursor !== null" testid="found">
                    @foreach ($found->items ?? [] as $person)
                        <x-combobox.row :id="$person->id" :name="$person->displayName" :detail="$person->email" person :photo-url="$person->photoUrl" :href="false" testid="foundPerson">
                            <form method="post" action="{{ route('admin.programs.instructors.add', ['programId' => $program->id, 'personId' => $person->id]) }}" class="m-0" data-mh-page>
                                @csrf
                                @method('put')
                                <input type="hidden" name="{{ TypedWords::FIELD }}" value="{{ $words }}">
                                <x-button small :of="$person->displayName" data-mh-combobox-act testid="addThisInstructor">Add</x-button>
                            </form>
                        </x-combobox.row>
                    @endforeach
                    @if ($found !== null)
                        <x-slot:pager><x-pager target="findResults" :list="$found" :cursor="$found->nextCursor" :name="FindProgramInstructor::CURSOR" :filters="[TypedWords::FIELD]" label="Pages of the people found" /></x-slot:pager>
                    @endif
                </x-combobox.rows>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="route('admin.programs.show', ['programId' => $program->id])" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
