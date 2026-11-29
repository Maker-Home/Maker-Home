{{--
    The section Email of one's own profile (App\Http\Controllers\Portal\Profile\ShowProfile), after its form,
    for a person who signs in: one card, the part #profileEmail. Its lines are App\Support\Portal\EmailLines'.
    Email is the address they sign in with and are written to, and its Edit leads to the page that changes it,
    a page of its own since it asks for the password ($changeEmail). Under it either the link Send messages to
    a different address, which opens its form in the modal (portal.profile.messageEmail), or, where they set
    one, the line Email for messages, marked Not confirmed with where the messages go meanwhile until its link
    is opened, with Edit, the same modal, and Remove, which asks first (<x-confirm-action>) and then acts in
    place with the record's tag ($removeEtag), its refusal drawn in this card. Each of these saves apart from
    the form, by its own press and its own confirmation, since each does what the record's Save does not: the
    new address is sent its confirming link, and Remove moves where the messages go (POR-9, MEM-21). Each
    moves the record's version tag, so it redraws the form with this card and the head (\App\Http\Controllers\Portal\Profile\ShowProfile::EMAIL),
    and the page asks first where the form holds changes not saved. While the old member system keeps the
    details, the link, Edit and Remove are drawn disabled with the reason.
--}}
@use('App\Http\Controllers\Portal\Profile\RemoveMessageEmail')
@use('App\Http\Controllers\Portal\Profile\ShowMessageEmailForm')
@use('App\Http\Controllers\Portal\Profile\ShowProfile')
@use('App\Support\Portal\EmailLines')
@php
    $forMessages = EmailLines::forMessages($person);
    $kept = $person->inChargeElsewhere === true;
    $messageForm = route('portal.profile.messageEmail');
    $removeRefusal = $faults->refusalFor(RemoveMessageEmail::FORM);
@endphp
<x-record-section id="emailSection" title="Email" card testid="email">
    <div id="profileEmail" data-mh-part>
        @if ($removeRefusal !== null)
            <x-refusal :refusal="$removeRefusal" />
        @endif
        <dl class="row mb-0">
            <dt class="col-12 col-sm-5">{{ EmailLines::EMAIL }}</dt>
            <dd class="col-12 col-sm-7" data-testid="detailsEmail">
                <span class="text-break">{{ EmailLines::email($person) ?? 'None' }}</span>
                <x-button small :href="$changeEmail" testid="changeEmail" class="ms-2">Edit</x-button>
                <div class="text-secondary small" data-testid="signInEmailHint">{{ $forMessages === null ? 'You sign in with this address and we send your messages to it.' : 'You sign in with this address.' }}</div>
                @if ($forMessages === null)
                    <div class="mt-1">
                        <x-permitted-action :when="! $kept" :label="ShowMessageEmailForm::TITLE" testid="addMessageEmail" small :words="EmailLines::KEPT_ELSEWHERE">
                            <a href="{{ $messageForm }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Profile\ShowProfile::EMAIL }}" data-testid="addMessageEmail">{{ ShowMessageEmailForm::TITLE }}</a>
                        </x-permitted-action>
                    </div>
                @endif
            </dd>
            @if ($forMessages !== null)
                <dt class="col-12 col-sm-5">{{ EmailLines::FOR_MESSAGES }}</dt>
                <dd class="col-12 col-sm-7 mb-0" data-testid="detailsEmailForMessages">
                    <span class="text-break">{{ $forMessages }}</span>
                    @if (EmailLines::waits($person))
                        <x-status tone="warning" data-testid="emailNotConfirmed">{{ EmailLines::NOT_CONFIRMED }}</x-status>
                        <div class="text-secondary" data-testid="emailWaiting">{{ EmailLines::waiting($person->signInAddress ?? '', $forMessages) }}</div>
                    @endif
                    <div class="d-flex flex-wrap gap-2 mt-1">
                        <x-permitted-action :when="! $kept" label="Edit" testid="changeMessageEmail" small :words="EmailLines::KEPT_ELSEWHERE">
                            <x-button small :href="$messageForm" modal :target="\App\Http\Controllers\Portal\Profile\ShowProfile::EMAIL" testid="changeMessageEmail">Edit</x-button>
                        </x-permitted-action>
                        <x-permitted-action :when="! $kept" label="Remove" testid="removeMessageEmail" small :words="EmailLines::KEPT_ELSEWHERE">
                            <x-confirm-action id="removeMessageEmail" testid="removeMessageEmail" label="Remove" :title="'Remove '.$forMessages.'?'" confirm="Remove" method="delete" small
                                              :action="route('portal.profile.messageEmail.remove')" :target="\App\Http\Controllers\Portal\Profile\ShowProfile::EMAIL" :etag="$removeEtag">
                                <p class="mb-0">Your messages go to the address you sign in with again. To use this address for messages later, add it again and confirm it.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    </div>
                </dd>
            @endif
        </dl>
    </div>
</x-record-section>
