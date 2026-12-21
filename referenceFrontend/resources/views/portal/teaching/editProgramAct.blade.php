{{--
    Edit the class, in The class section of the class's options
    (App\Http\Controllers\Portal\Teaching\ProgramTextEntry): a link that opens the page of the program's description
    and picture in the same dialog, whose save closes it and redraws the card. $editProgram is the act, or null for
    a session of an event, which has none. Drawn disabled with the words that only the program's instructors can
    edit it where the person is not on the program's list of instructors.
--}}
@use('App\Http\Controllers\Portal\Teaching\ShowProgramText')
@if ($editProgram !== null)
    <div data-testid="editProgramAct">
        <x-permitted-action :when="$editProgram['allowed']" :label="ShowProgramText::TITLE" testid="editProgram" class="w-100" :words="ShowProgramText::ONLY_INSTRUCTORS">
            <x-button class="w-100" :href="$editProgram['address']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="editProgram">{{ ShowProgramText::TITLE }}</x-button>
        </x-permitted-action>
    </div>
@endif
