{{--
    The rows of the field Program on the New session page (App\Http\Controllers\Admin\Picks\SearchPrograms,
    docs/design.md EVT-1): the programs found ($found, each its id, name, type and the line of its next
    session), then New program… ({@see App\Support\Admin\Programs\ProgramPickWords}), always last, as the
    kit's combobox rows (<x-combobox.rows>), which the box of New session moves into its list as a person
    types. With script off it is a page of its own, the box Name with Search over the rows: each row is a
    link back to New session for that program, and New program… to New session with it chosen. $more says
    there are more programs than drawn; $refusal is a refused list in the server's words; $whyOff draws the
    box disabled with the kit's sentence, and no rows.
--}}
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Support\Admin\Programs\ProgramPickWords')
<x-layouts.admin title="Choose a program" width="reading">
    <x-page-header title="Choose a program" :back="route('admin.sessions.new')" back-label="Back to New session" />
    <x-combobox :source="route('admin.picks.programs')" label="Program" :words="$words" width="long" before="rows" :fewest="1" :why-off="$whyOff" id="programFind" testid="programFind" data-mh-target="programsFound" />
    @if ($whyOff === null)
        <div id="programsFound" data-mh-part>
            <x-combobox.rows :words="$words" :refusal="$refusal" :more="$more" :shown="\App\Http\Controllers\Admin\Picks\SearchPrograms::MOST" testid="programRows">
                @foreach ($found as $program)
                    <x-combobox.row :id="$program['id']" :name="$program['name']" :type="$program['type']" :detail="$program['detail']" :href="route('admin.sessions.new', ['program' => $program['id']])" testid="programRow" />
                @endforeach
                <x-combobox.row :id="SessionInput::NEW_PROGRAM" :name="ProgramPickWords::NEW_PROGRAM" :detail="ProgramPickWords::NEW_PROGRAM_DETAIL" :href="route('admin.sessions.new', ['program' => SessionInput::NEW_PROGRAM])" testid="newProgramRow" />
            </x-combobox.rows>
        </div>
    @endif
</x-layouts.admin>
