{{--
    The one form that changes a notification's text and its shared places
    (App\Http\Controllers\Admin\Notifications\ShowNotificationForm): its long and its short version, each
    where it has it, with the channels that carry it, a Preview of each, and its chat channels, the places
    saved, or one empty row where there are none, with Remove on each and "+ Add channel" under them
    (<x-repeater>, admin.notifications.placeRow). Each field carries the value the page drew it with
    (`drawn[...]`), so only what the person changes is sent, and the form the notification's version tag as
    the page read it (App\Support\Admin\RecordTags), or, after a press of Add, Remove or Preview, the tag it
    was sent with.

    A form's own page (<x-modal-page>), which Edit in the head of the notification's page opens in a modal;
    its save redraws the text's card there (ShowNotification::WORDING), and a refusal draws it again here,
    marked on its field. A Preview draws the form again here with what was typed and, under it, what would
    be sent, which scrolls into view (data-mh-reveal): nothing is sent and nothing is saved. Where the person
    may neither change nor preview it ($mayWriteText) the fields are drawn inside a disabled fieldset; each
    Preview and Save are drawn disabled where the person may not make its call.
--}}
@php
    use App\ApiClient\WordingVersion;
    use App\Http\Controllers\Admin\Notifications\ChangeNotification;
    use App\Support\Admin\NotificationVersions;
    $versions = [];
    if ($notification->longVersion !== null) {
        $versions[] = ['version' => WordingVersion::Long, 'subject' => $notification->longVersion->subject, 'body' => $notification->longVersion->body, 'channels' => $notification->longVersion->channels];
    }
    if ($notification->shortVersion !== null) {
        $versions[] = ['version' => WordingVersion::Short, 'subject' => null, 'body' => $notification->shortVersion->body, 'channels' => $notification->shortVersion->channels];
    }
    $places = $notification->sharedPlaces;
    // Sent back by Add, Remove or Preview (App\Services\Admin\AdminFeedback::sentBack()), the form keeps the tag it was sent with, as after a refusal.
    $sentBack = session(\App\Services\Admin\AdminFeedback::SENT_BACK) === ChangeNotification::FORM;
@endphp
<x-layouts.admin title="Edit the text" width="full">
    <x-modal-page title="Edit the text" id="notificationText" testid="wordingForm" save="Save" width="full"
                  :back="route('admin.notifications.show', ['notificationKey' => $notification->key])"
                  :action="route('admin.notifications.change', ['notificationKey' => $notification->key])"
                  :refusal="$refusal" :etag="\App\Support\Admin\RecordTags::forForm(request(), $sentBack ? ChangeNotification::FORM : null, $notification->etag)"
                  :saveDisabled="$mayChange ? null : \App\Support\Kit\NoPermission::WORDS">
        <x-slot:line>You may be asked to confirm it is you.</x-slot:line>
        <fieldset {{ $mayWriteText ? '' : 'disabled' }}>
            @foreach ($versions as $shown)
                @php
                    $field = NotificationVersions::field($shown['version']);
                    $hasSubject = $shown['version'] === WordingVersion::Long;
                    $subjectField = $field.'.subject';
                    $bodyField = $field.'.body';
                    $subjectAtFault = $refusal !== null && $refusal->concerns($subjectField);
                    $bodyAtFault = $refusal !== null && ($refusal->concerns($bodyField) || $refusal->concerns($field));
                    $bodyMessage = $refusal?->fields[$bodyField] ?? $refusal?->fields[$field] ?? null;
                @endphp
                <fieldset class="mb-4" data-testid="version">
                    <legend class="h4">{{ NotificationVersions::name($shown['version']) }}</legend>
                    <p class="form-hint" id="carriedBy{{ $loop->index }}">{{ NotificationVersions::carriedBy($shown['channels']) }}</p>
                    @if ($hasSubject)
                        <input type="hidden" name="drawn[{{ $field }}][subject]" value="{{ $shown['subject'] ?? '' }}">
                    @endif
                    <input type="hidden" name="drawn[{{ $field }}][body]" value="{{ $shown['body'] }}">
                    @if ($hasSubject)
                        <div class="mb-2">
                            <label class="form-label" for="subject{{ $loop->index }}">Subject</label>
                            <input type="text" @class(['form-control', 'is-invalid' => $subjectAtFault]) id="subject{{ $loop->index }}" name="{{ $field }}[subject]" value="{{ old($subjectField, $shown['subject'] ?? '') }}" @if ($subjectAtFault) aria-invalid="true" aria-describedby="subject{{ $loop->index }}Error" @endif>
                            @if ($subjectAtFault)
                                <div class="invalid-feedback" id="subject{{ $loop->index }}Error">{{ $refusal->fields[$subjectField] }}</div>
                            @endif
                        </div>
                    @endif
                    <div class="mb-2">
                        <label class="form-label" for="body{{ $loop->index }}">Message</label>
                        <textarea @class(['form-control', 'is-invalid' => $bodyAtFault]) id="body{{ $loop->index }}" name="{{ $field }}[body]" rows="6" aria-describedby="carriedBy{{ $loop->index }}{{ $bodyAtFault ? ' body'.$loop->index.'Error' : '' }}" @if ($bodyAtFault) aria-invalid="true" @endif>{{ old($bodyField, $shown['body']) }}</textarea>
                        @if ($bodyAtFault)
                            <div class="invalid-feedback" id="body{{ $loop->index }}Error">{{ $bodyMessage }}</div>
                        @endif
                    </div>
                    <x-button :formaction="route('admin.notifications.preview', ['notificationKey' => $notification->key])" name="previewVersion" :value="$shown['version']->value" operation="previewNotification" :testid="'preview-'.$shown['version']->value">Preview the {{ mb_strtolower(NotificationVersions::name($shown['version'])) }}</x-button>
                </fieldset>
            @endforeach

            @if ($showPlaces)
                <fieldset class="mb-4" data-testid="sharedPlaces">
                    <legend class="h4">Chat channels it is sent to</legend>
                    <p class="form-hint">A message with personal details cannot go to a channel.</p>
                    <input type="hidden" name="drawn[placeCount]" value="{{ count($places) }}">
                    @foreach ($places as $drawnRow => $drawnPlace)
                        <input type="hidden" name="drawn[places][{{ $drawnRow }}][pluginId]" value="{{ $drawnPlace->pluginId }}">
                        <input type="hidden" name="drawn[places][{{ $drawnRow }}][place]" value="{{ $drawnPlace->place }}">
                    @endforeach
                    @php
                        // The places saved, or the rows the form sent back.
                        $sentRows = old('places');
                        $placeRows = [];
                        if (is_array($sentRows)) {
                            foreach ($sentRows as $at => $sentRow) {
                                $sentRow = is_array($sentRow) ? $sentRow : [];
                                $placeRows[(int) $at] = ['pluginId' => is_string($sentRow['pluginId'] ?? null) ? $sentRow['pluginId'] : '', 'place' => is_string($sentRow['place'] ?? null) ? $sentRow['place'] : ''];
                            }
                        } else {
                            foreach ($places as $savedPlace) {
                                $placeRows[] = ['pluginId' => $savedPlace->pluginId, 'place' => $savedPlace->place];
                            }
                        }
                    @endphp
                    <x-repeater name="places" thing="channel" :rows="$placeRows" :blank="['pluginId' => '', 'place' => '']" row="admin.notifications.placeRow"
                                :with="['transports' => $transports, 'refusal' => $refusal]" />
                </fieldset>
            @endif

        </fieldset>
        @if ($preview !== null)
            <section class="card mt-3" id="preview" aria-labelledby="previewTitle" data-mh-reveal data-testid="preview">
                <div class="card-header"><h2 class="card-title" id="previewTitle">Preview of the {{ mb_strtolower($preview['version'] ?? '') }}</h2></div>
                <div class="card-body">
                    <p class="text-secondary">As it would be sent. Nothing was sent and nothing was saved.</p>
                    @if (($preview['subject'] ?? null) !== null)
                        <p><strong>{{ $preview['subject'] }}</strong></p>
                    @endif
                    <pre class="mb-0" tabindex="0">{{ $preview['body'] ?? '' }}</pre>
                </div>
            </section>
        @endif
    </x-modal-page>
</x-layouts.admin>
