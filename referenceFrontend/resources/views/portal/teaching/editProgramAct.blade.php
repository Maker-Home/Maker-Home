{{--
    Edit the class, among a class's card's rare acts in its foot
    (App\Http\Controllers\Portal\Teaching\ProgramTextEntry): a link that opens the page of the program's description and picture in the modal,
    whose save redraws the foot. $editProgram is the act, or null for a session, which has none.
    Drawn disabled with the words that only the program's instructors can edit it where the person is not
    on the program's list of instructors.
--}}
@use('App\Http\Controllers\Portal\Teaching\ShowProgramText')
@if ($editProgram !== null)
    <div class="mh-teach__asks" data-testid="editProgramAct">
        <x-permitted-action :when="$editProgram['allowed']" :label="ShowProgramText::TITLE" testid="editProgram" small :words="ShowProgramText::ONLY_INSTRUCTORS">
            <x-button small :href="$editProgram['address']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="editProgram">{{ ShowProgramText::TITLE }}</x-button>
        </x-permitted-action>
    </div>
@endif
