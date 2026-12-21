{{--
    The messages about a registration (App\Http\Controllers\Portal\Registrations\ShowRegistrationMessages and
    App\Http\Controllers\Portal\Teaching\ShowTeachingMessages, EVT-46), a page of its own made for a phone
    (<x-modal-page>): the title, a line under it where the page gives one ($line), the thread newest first
    ($rows, each with who wrote it, when, its words and the line of attachments not kept), then the box to
    write in ($label) and Send, drawn disabled with the kit's sentence where the page gives one
    ($saveDisabled). Where the thread is closed ($open false) the page's line ($closed) stands in the form's
    place, with no box and no Send. A refusal is drawn above the form in the server's words, with what was
    typed kept. $idempotencyKey is the key the form sends, so a second press sends once. $layout is the page's
    layout, the portal's unless an admin's page gives its own. $changes, where true, marks a page whose read marks
    the thread read, so the card under the modal is redrawn once it closes.
--}}
@use('App\Http\Controllers\Portal\Registrations\ShowRegistrationMessages')
@use('App\Support\Admin\IdempotencyKeys')
<x-dynamic-component :component="$layout ?? 'layouts.portal'" :title="$title" width="reading">
    @if ($open)
        <x-modal-page :title="$title" id="registrationMessages" testid="registrationMessagesForm" save="Send"
                      :back="$back" :action="$action" :refusal="$faults->refusalFor($form)" :save-disabled="$saveDisabled" :changes="$changes ?? false">
            <x-slot:line>{{ $line ?? '' }}</x-slot:line>
            <x-feature::sessions.message-thread :rows="$rows" />
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <x-field :form="$form" :faults="$faults" field="text" :label="$label" type="textarea" required rows="4" :maxlength="ShowRegistrationMessages::MOST" testid="messageText" />
        </x-modal-page>
    @else
        <x-page-header :title="$title" :back="$back" back-label="Back" />
        @if (($line ?? null) !== null)
            <p class="text-secondary">{{ $line }}</p>
        @endif
        <x-feature::sessions.message-thread :rows="$rows" />
        @if ($closed !== null)
            <p class="text-secondary mb-0" data-testid="messagesClosed">{{ $closed }}</p>
        @endif
    @endif
</x-dynamic-component>
