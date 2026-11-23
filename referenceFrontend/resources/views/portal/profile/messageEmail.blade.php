{{--
    The form that sends one's own messages to an address other than the one they sign in with
    (App\Http\Controllers\Portal\Profile\ShowMessageEmailForm): a form's own page (<x-modal-page>), which the
    profile opens in a modal over itself, and which is a page of its own with script off. $signIn is the
    address they sign in with, which it names; $value the separate address they set, or empty; $form the
    form's name, $action where it is sent and $back the profile. A refusal of it comes back to this page in
    the API's words, with what was typed and the field marked. It carries $etag, the version tag of the
    record it was drawn with (App\Support\Admin\RecordTags).
--}}
@use('App\Http\Controllers\Portal\Profile\ShowMessageEmailForm')
@use('App\Http\Controllers\Portal\Profile\SetMessageEmail')
@use('App\Support\Portal\EmailLines')
<x-layouts.portal :title="ShowMessageEmailForm::TITLE" width="reading">
    <x-modal-page :title="ShowMessageEmailForm::TITLE" id="messageEmail" :testid="$form.'Form'" save="Save" method="put"
                  :back="$back" :action="$action" :refusal="$faults->refusalFor($form)" :etag="$etag">
        @if ($signIn !== null)
            <p data-testid="messageEmailSignIn">You still sign in with {{ $signIn }}.</p>
        @endif
        @include('portal.shared.field', ['field' => SetMessageEmail::FIELD, 'name' => SetMessageEmail::FIELD, 'label' => EmailLines::FOR_MESSAGES, 'type' => 'email', 'autocomplete' => 'email', 'value' => $value])
    </x-modal-page>
</x-layouts.portal>
