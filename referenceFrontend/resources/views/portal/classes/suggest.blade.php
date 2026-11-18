{{--
    The form of a suggestion (App\Http\Controllers\Portal\Classes\ShowSuggestClass, EVT-17), a page of its
    own that the page of classes opens in the modal (<x-modal-page>): Name, Description, the days and the
    times that suit (portal/classes/times.blade.php), and Submit. A refusal is drawn at the top in the
    server's words, at its field, with what was typed kept. $key is the key the form sends, so a second
    press suggests once.
--}}
@use('App\Http\Controllers\Portal\Classes\ShowSuggestClass')
@use('App\Http\Controllers\Portal\Classes\SuggestClass')
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.portal :title="ShowSuggestClass::TITLE" width="reading">
    <x-modal-page :title="ShowSuggestClass::TITLE" id="suggestClass" testid="suggestClassForm" save="Submit"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)">
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $key }}">
        @include('admin.shared.field', ['form' => $form, 'field' => SuggestClass::FIELD.'.name', 'name' => SuggestClass::FIELD.'[name]', 'label' => 'Name', 'required' => true])
        @include('admin.shared.field', ['form' => $form, 'field' => SuggestClass::FIELD.'.description', 'name' => SuggestClass::FIELD.'[description]', 'label' => 'Description', 'type' => 'textarea', 'required' => true])
        @include('portal.classes.times', ['prefix' => 'suggestClass'])
    </x-modal-page>
</x-layouts.portal>
