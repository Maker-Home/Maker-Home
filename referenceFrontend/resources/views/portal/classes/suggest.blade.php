{{--
    The form of a suggestion (App\Http\Controllers\Portal\Classes\ShowSuggestProgram, EVT-17), a page of its
    own that the page of classes opens in the modal (<x-modal-page>): Name, Description, Area, a choice of
    No area or one of $areas (what listSessionAreas gave; a ShownRefusal draws it disabled with the kit's
    sentence), the days and the times that suit (portal/classes/times.blade.php), and Send. A refusal is drawn at the top in the
    server's words, at its field, with what was typed kept. $key is the key the form sends, so a second
    press suggests once.
--}}
@use('App\Http\Controllers\Portal\Classes\ShowSuggestProgram')
@use('App\Http\Controllers\Portal\Classes\SuggestProgram')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="ShowSuggestProgram::TITLE" width="reading">
    <x-modal-page :title="ShowSuggestProgram::TITLE" id="suggestClass" testid="suggestClassForm" save="Send"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        <x-field :form="$form" :faults="$faults" :field="SuggestProgram::FIELD.'.name'" :name="SuggestProgram::FIELD.'[name]'" label="Name" width="long" required />
        <x-field :form="$form" :faults="$faults" :field="SuggestProgram::FIELD.'.description'" :name="SuggestProgram::FIELD.'[description]'" label="Description" type="textarea" required />
        <x-field :form="$form" :faults="$faults" :field="SuggestProgram::FIELD.'.areaId'" :name="SuggestProgram::FIELD.'[areaId]'" label="Area" type="select" width="long" testid="suggestionArea"
                 :options="['' => 'No area', ...($areas instanceof \App\Support\Api\ShownRefusal ? [] : collect($areas)->mapWithKeys(static fn ($area): array => [$area->id => $area->name])->all())]"
                 :no-permission="$areas instanceof \App\Support\Api\ShownRefusal" hint="Its stewards are told of it, and you can message them." />
        @include('portal.classes.times', ['prefix' => 'suggestClass'])
    </x-modal-page>
</x-layouts.portal>
