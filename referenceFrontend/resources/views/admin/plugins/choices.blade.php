{{--
    What a plugin's setting may be picked as (App\Http\Controllers\Admin\Plugins\SearchPluginChoices, INT-17):
    the kit's combobox Name, which searches the plugin's list again (admin.plugins.choices, for $pluginId and $list), and the picks found ($found,
    each its id and name), up to ten, as the combobox's rows, the last line saying to type more where the
    list holds more ($more). The plugin's page reads the rows into the picker a person types in. With
    script off the page lists them, and Back leads to the plugin's page ($back). $whyOff is the kit's
    sentence where the person may not read the list: the box is drawn disabled with it, and no rows.
    $refusal a refused list in the server's words.
--}}
<x-layouts.admin title="Choose from the list" width="reading">
    <x-page-header title="Choose from the list" :back="$back" back-label="Back to the plugin" />
    <x-combobox :source="route('admin.plugins.choices', ['pluginId' => $pluginId, 'list' => $list])" label="Name" :words="$words" width="long" before="rows" :fewest="1" :why-off="$whyOff" id="choiceFind" testid="choiceFind" data-mh-target="choiceResults" />
    @if ($whyOff === null)
        <div id="choiceResults" data-mh-part>
            <x-combobox.rows :words="$words" :refusal="$refusal" :more="$more" testid="choicesFound">
                @foreach ($found as $choice)
                    <x-combobox.row :id="$choice->id" :name="$choice->name" testid="choiceRow" />
                @endforeach
            </x-combobox.rows>
        </div>
    @endif
</x-layouts.admin>
