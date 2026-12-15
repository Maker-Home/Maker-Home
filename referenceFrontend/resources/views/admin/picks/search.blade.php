{{--
    The search a line of pills adds from (App\Http\Controllers\Admin\Picks\PickSearch): $title ("Add a
    certification"), the kit's combobox Name ($source, the page's own route), and the things found
    ($found, each its id, name and type's words or null), up to 20, as the combobox's rows. Each row
    carries its id, name and type, which the line's combobox reads into its list and adds as a pill, and
    its name is a link that, with script off, leads back to the form with it added (admin.picks.add). With
    script off the page is reached from the line's add control with the form's typing kept ($line names
    the line, $back the form's page): Search keeps both, and Cancel leads back to the form as it was
    typed. $within is the record the set is within (a program, for its instructors), kept in the address
    the box asks, and $none the words where nothing was typed and nothing is found, or null for the kit's.
    $whyOff is the kit's sentence where the person may not see the set: the box is drawn disabled
    with it, and no rows. $refusal a refused list in the server's words.
--}}
@use('App\Http\Controllers\Admin\Picks\AddPick')
@use('App\Support\Kit\Pills')
<x-layouts.admin :title="$title" width="reading">
    <x-page-header :title="$title" :back="$back" back-label="Back to the form" />
    <x-combobox :source="route($source, $within === null ? [] : [Pills::WITHIN => $within])" label="Name" :words="$words" width="long" before="rows" :fewest="1" :why-off="$whyOff" id="pickFind" testid="pickFind" data-mh-target="findResults">
        @if ($line !== null)
            <input type="hidden" name="{{ Pills::FOR }}" value="{{ $line }}">
        @endif
        @if ($within !== null)
            <input type="hidden" name="{{ Pills::WITHIN }}" value="{{ $within }}">
        @endif
    </x-combobox>
    @if ($whyOff === null)
        <div id="findResults" data-mh-part>
            <x-combobox.rows :words="$words" :refusal="$refusal" :none="$none ?? \App\Support\Kit\Combobox::NO_RESULTS" testid="pickFound">
                @foreach ($found as $thing)
                    <x-combobox.row :id="$thing['id']" :name="$thing['name']" :type="$thing['type']" :href="route('admin.picks.add', [AddPick::ID => $thing['id'], AddPick::NAME => $thing['name'], AddPick::TYPE => $thing['type']])" testid="pickResult" />
                @endforeach
            </x-combobox.rows>
        </div>
    @endif
</x-layouts.admin>
