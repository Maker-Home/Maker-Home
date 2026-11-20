{{--
    One notification (App\Http\Controllers\Admin\Notifications\ShowNotification): what it is, its long and
    its short version, each with the channels that carry it and a preview, its shared places, and a test
    of each version sent to the person alone. It is a detail page: what the notification is, and the
    test, stand in the side column, which comes first on a phone; the wording is the main column. The
    notification and its trigger are named in words, as the catalogue names them; its key is shown once,
    under what it is, as the name it is found by. Where the person may not manage notifications
    ($mayManage), the form is drawn inside a disabled fieldset, and its Preview and Save, and each test,
    are drawn disabled.

    Each press acts in place: a test redraws its card (ShowNotification::TEST), Save and each Preview the
    text's card and the preview (ShowNotification::WORDING). A refusal of a test is drawn in the test's
    card ($testRefusal), and one of the text in the text's card ($refusal); the preview is always drawn as
    a part, empty where there is none, and a preview shown scrolls into view (data-mh-reveal). The text's form
    carries the notification's version tag as the page read it (App\Support\Admin\RecordTags).
--}}
@php
    use App\ApiClient\WordingVersion;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\NotificationVersions;
    // Each version the notification has: its wording as saved, the subject only in the long one.
    $versions = [];
    if ($notification->longVersion !== null) {
        $versions[] = ['version' => WordingVersion::Long, 'subject' => $notification->longVersion->subject, 'body' => $notification->longVersion->body, 'channels' => $notification->longVersion->channels];
    }
    if ($notification->shortVersion !== null) {
        $versions[] = ['version' => WordingVersion::Short, 'subject' => null, 'body' => $notification->shortVersion->body, 'channels' => $notification->shortVersion->channels];
    }
    $places = $notification->sharedPlaces;
    // Dotted parts in words, each but the first in small letters, as the catalogue writes them.
    $spoken = static fn (string $key, string $between): string => ucfirst(implode($between, array_map(
        static fn (string $part): string => mb_strtolower(\App\Support\Admin\Words::of($part)),
        explode('.', $key),
    )));
    $title = $spoken($notification->key, ': ');
    $trigger = $notification->hook === null ? '—' : $spoken(is_string($notification->hook) ? $notification->hook : $notification->hook->value, ' ');
@endphp
<x-layouts.admin :title="$title">
    <x-page-header :title="$title" :back="route('admin.notifications')" back-label="Notifications" />

    <x-admin.feedback :notice="$notice" />

    <x-split>
        <x-slot:side>
            <section class="card" aria-labelledby="definitionTitle">
                <div class="card-header"><h2 class="card-title" id="definitionTitle">What it is</h2></div>
                <div class="card-body">
                    <dl class="row mb-0" data-testid="definition">
                        <dt class="col-sm-5">Sent when</dt>
                        <dd class="col-sm-7">{{ $trigger }}</dd>
                        <dt class="col-sm-5">Recipients</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::audience($notification->audience) }}</dd>
                        <dt class="col-sm-5">Sent by</dt>
                        <dd class="col-sm-7">{{ implode(', ', array_map(IntegrationWords::channel(...), $notification->channels)) }}</dd>
                        <dt class="col-sm-5">When it is sent</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::timing($notification->timing) }}</dd>
                        <dt class="col-sm-5">People can turn it off</dt>
                        <dd class="col-sm-7">{{ $notification->canBeTurnedOff ? 'Yes' : 'No' }}</dd>
                        <dt class="col-sm-5">Key</dt>
                        <dd class="col-sm-7"><code>{{ $notification->key }}</code></dd>
                    </dl>
                </div>
            </section>

            @if ($versions !== [])
                <section class="card mt-3" id="notificationTest" data-mh-part aria-labelledby="testTitle">
                    <div class="card-header"><h2 class="card-title" id="testTitle">Send yourself a test</h2></div>
                    <div class="card-body">
                        @if ($testRefusal !== null)
                            <x-refusal :refusal="$testRefusal" />
                        @endif
                        <p class="text-secondary">Only you get it. It uses the saved text and is marked as a test.</p>
                        <div class="btn-list">
                            @foreach ($versions as $shown)
                                <form method="post" action="{{ route('admin.notifications.test', ['notificationKey' => $notification->key]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Notifications\ShowNotification::TEST }}" data-testid="testForm">
                                    @csrf
                                    <input type="hidden" name="version" value="{{ $shown['version']->value }}">
                                    <input type="hidden" name="idempotencyKey" value="{{ $testKeys[$shown['version']->value] }}">
                                    <x-permitted-action :when="$mayManage" :label="'Send a test of the '.mb_strtolower(NotificationVersions::name($shown['version']))" :testid="'sendTest-'.$shown['version']->value">
                                        <button type="submit" class="btn btn-outline-secondary" data-testid="sendTest-{{ $shown['version']->value }}">Send a test of the {{ mb_strtolower(NotificationVersions::name($shown['version'])) }}</button>
                                    </x-permitted-action>
                                </form>
                            @endforeach
                        </div>
                    </div>
                </section>
            @endif
        </x-slot:side>

            <section class="card" id="notificationWording" data-mh-part aria-labelledby="wordingTitle">
                <div class="card-header"><h2 class="card-title" id="wordingTitle">Text</h2></div>
                <div class="card-body">
                    @if ($refusal !== null)
                        <x-refusal :refusal="$refusal" />
                    @endif
                    <form method="post" action="{{ route('admin.notifications.change', ['notificationKey' => $notification->key]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Notifications\ShowNotification::WORDING }}" data-testid="wordingForm" novalidate>
                        @csrf
                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $notification->etag)" />
                        <fieldset {{ $mayManage ? '' : 'disabled' }}>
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
                                    <x-permitted-action :when="$mayManage" :label="'Preview the '.mb_strtolower(NotificationVersions::name($shown['version']))" :testid="'preview-'.$shown['version']->value">
                                        <button type="submit" class="btn btn-outline-primary" formaction="{{ route('admin.notifications.preview', ['notificationKey' => $notification->key]) }}" name="previewVersion" value="{{ $shown['version']->value }}" data-testid="preview-{{ $shown['version']->value }}">Preview the {{ mb_strtolower(NotificationVersions::name($shown['version'])) }}</button>
                                    </x-permitted-action>
                                </fieldset>
                            @endforeach

                            @if ($showPlaces)
                                <fieldset class="mb-4" data-testid="sharedPlaces">
                                    <legend class="h4">Chat channels it is sent to</legend>
                                    <p class="form-hint">A message with personal details cannot go to a channel. Leave a row empty to remove it.</p>
                                    <input type="hidden" name="drawn[placeCount]" value="{{ count($places) }}">
                                    @foreach ($places as $drawnRow => $drawnPlace)
                                        <input type="hidden" name="drawn[places][{{ $drawnRow }}][pluginId]" value="{{ $drawnPlace->pluginId }}">
                                        <input type="hidden" name="drawn[places][{{ $drawnRow }}][place]" value="{{ $drawnPlace->place }}">
                                    @endforeach
                                    @php
                                        // One row for each place saved and each row the form sent back, and one empty row.
                                        $sentRows = old('places');
                                        $rowCount = count($places) + 1;
                                        if (is_array($sentRows) && $sentRows !== []) {
                                            $rowCount = max($rowCount, max(array_map('intval', array_keys($sentRows))) + 1);
                                        }
                                    @endphp
                                    @foreach (range(0, $rowCount - 1) as $row)
                                        @php
                                            $place = $places[$row] ?? null;
                                            $pluginField = 'places.'.$row.'.pluginId';
                                            $placeField = 'places.'.$row.'.place';
                                            $pluginAtFault = $refusal !== null && $refusal->concerns($pluginField);
                                            $placeAtFault = $refusal !== null && $refusal->concerns($placeField);
                                            $chosen = old($pluginField, $place?->pluginId ?? '');
                                        @endphp
                                        <div class="row g-2 mb-2" data-testid="sharedPlace">
                                            <div class="col-12 col-md-6">
                                                <label class="form-label" for="placePlugin{{ $row }}">Chat service</label>
                                                @if ($transports !== null)
                                                    <select @class(['form-select', 'is-invalid' => $pluginAtFault]) id="placePlugin{{ $row }}" name="places[{{ $row }}][pluginId]" @if ($pluginAtFault) aria-invalid="true" aria-describedby="placePlugin{{ $row }}Error" @endif>
                                                        <option value="">None</option>
                                                        @foreach ($transports as $transport)
                                                            <option value="{{ $transport->id }}" @selected($chosen === $transport->id)>{{ $transport->name }}</option>
                                                        @endforeach
                                                        @if ($chosen !== '' && ! in_array($chosen, array_map(static fn (\App\ApiClient\Plugin $transport): string => $transport->id, $transports), true))
                                                            <option value="{{ $chosen }}" selected>A chat service this page cannot name</option>
                                                        @endif
                                                    </select>
                                                @else
                                                    <input type="text" @class(['form-control', 'is-invalid' => $pluginAtFault]) id="placePlugin{{ $row }}" name="places[{{ $row }}][pluginId]" value="{{ $chosen }}" autocomplete="off" aria-describedby="placePlugin{{ $row }}Hint{{ $pluginAtFault ? ' placePlugin'.$row.'Error' : '' }}" @if ($pluginAtFault) aria-invalid="true" @endif>
                                                    <div class="form-hint" id="placePlugin{{ $row }}Hint">The chat plugin's id, from its page under Plugins.</div>
                                                @endif
                                                @if ($pluginAtFault)
                                                    <div class="invalid-feedback" id="placePlugin{{ $row }}Error">{{ $refusal->fields[$pluginField] }}</div>
                                                @endif
                                            </div>
                                            <div class="col-12 col-md-6">
                                                <label class="form-label" for="placeName{{ $row }}">Channel</label>
                                                <input type="text" @class(['form-control', 'is-invalid' => $placeAtFault]) id="placeName{{ $row }}" name="places[{{ $row }}][place]" value="{{ old($placeField, $place?->place ?? '') }}" autocomplete="off" @if ($placeAtFault) aria-invalid="true" aria-describedby="placeName{{ $row }}Error" @endif>
                                                @if ($placeAtFault)
                                                    <div class="invalid-feedback" id="placeName{{ $row }}Error">{{ $refusal->fields[$placeField] }}</div>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </fieldset>
                            @endif

                            <p class="text-secondary">You may be asked to confirm it is you.</p>
                            <x-permitted-action :when="$mayManage" label="Save the text" testid="saveText">
                                <button type="submit" class="btn btn-primary" data-testid="saveText">Save the text</button>
                            </x-permitted-action>
                        </fieldset>
                    </form>
                </div>
            </section>

            <div id="notificationPreview" data-mh-part>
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
            </div>
    </x-split>
</x-layouts.admin>
