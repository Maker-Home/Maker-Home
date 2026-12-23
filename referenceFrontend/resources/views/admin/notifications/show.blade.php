{{--
    One notification, a page that is its form in the sections Text and Chat channels, with Preview, a test of
    each version and its switch in More, and the sections What it is and Preview after the form (NTF-1, SLK-5,
    ADM-1). $steps is the way back and the stepping; $saveWhyOff why Save is drawn disabled; $etag its
    version tag; $testKeys an idempotency key for each test send; $textOpen whether the person may change or
    preview the text, the fields drawn inside a disabled fieldset with the kit's words where not; $preview what
    would be sent, once a Preview was pressed, which scrolls into view; $sentBack what was typed, put back with
    the tag it was sent with after a refusal or a press of Add, Remove or Preview with script off; and $kept the
    page it was opened from, which every address of the page keeps and the form carries as a hidden field, so it
    survives the dialog that confirms it is you. Each field carries the value the page drew it with, so only
    what the person changes is sent. Preview sends the page's form and only shows, redrawing the head and the
    preview; a test uses the saved text, is sent to the person alone and redraws the head; Enable acts at the
    first press and Disable behind an "are you sure", each with the version tag and redrawing the head and the
    form, since the tag moves; each is drawn disabled with the kit's sentence where the person may not make its
    call, and a test's or a switch's refusal is the page's notice. After a refusal each field the API names is
    marked.
--}}
@use('App\ApiClient\WordingVersion')
@use('App\Http\Controllers\Admin\Notifications\ChangeNotification')
@use('App\Http\Controllers\Admin\Notifications\SendNotificationTest')
@use('App\Http\Controllers\Admin\Notifications\ShowNotification')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\IntegrationWords')
@use('App\Support\Admin\Lists\ListUrl')
@use('App\Support\Admin\NotificationVersions')
@use('App\Support\Kit\NoPermission')
@php
    $form = ChangeNotification::FORM;
    $refusal = $faults->refusalFor($form);
    // Each version the notification has: its wording as saved, the subject only in the long one.
    $versions = [];
    if ($notification->longVersion !== null) {
        $versions[] = ['version' => WordingVersion::Long, 'subject' => $notification->longVersion->subject, 'body' => $notification->longVersion->body, 'channels' => $notification->longVersion->channels];
    }
    if ($notification->shortVersion !== null) {
        $versions[] = ['version' => WordingVersion::Short, 'subject' => null, 'body' => $notification->shortVersion->body, 'channels' => $notification->shortVersion->channels];
    }
    $destinations = $notification->destinations;
    // Dotted parts in words, each but the first in small letters, as the catalogue writes them.
    $spoken = static fn (string $key, string $between): string => ucfirst(implode($between, array_map(
        static fn (string $part): string => mb_strtolower(\App\Support\Admin\Words::of($part)),
        explode('.', $key),
    )));
    $title = $spoken($notification->key, ': ');
    $trigger = $notification->hook === null ? '—' : $spoken(is_string($notification->hook) ? $notification->hook : $notification->hook->value, ' ');
    $sections = ['notificationTextSection' => 'Text'];
    if ($showDestinations) {
        $sections['notificationPlacesSection'] = 'Chat channels';
    }
    $sections['notificationAboutSection'] = 'What it is';
    $switchable = $notification->alwaysEnabled !== true;
    [$statusTone, $statusWords] = match (true) {
        ! $switchable => ['info', \App\Support\Admin\NotificationGroupSwitch::ALWAYS_PAGE_LINE],
        $notification->enabled => ['success', \App\Support\Admin\NotificationGroupSwitch::ON],
        default => ['warning', \App\Support\Admin\NotificationGroupSwitch::OFF_PAGE_LINE],
    };
    if ($preview !== null) {
        $sections['notificationPreviewSection'] = 'Preview';
    }
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="notificationHead" :form="ShowNotification::FORM_ID" :save-why-off="$saveWhyOff" :sections="$sections"
                   :discard="route('admin.notifications.show', ['notificationKey' => $notification->key, ...$kept])" :redraw="ShowNotification::DETAILS" :changed="$faults->form === $form || $sentBack" :tone="$statusTone">
        <x-slot:line><x-status :tone="$statusTone" data-testid="notificationState">{{ $statusWords }}</x-status></x-slot:line>
        @if ($versions !== [] || $switchable)
            <x-slot:actions>
                <x-dropdown.header data-testid="typedText">Preview uses the text in the form</x-dropdown.header>
                @foreach ($versions as $shown)
                    <x-dropdown.item :form="ShowNotification::FORM_ID" :formaction="route('admin.notifications.preview', ['notificationKey' => $notification->key, ...$kept])" name="previewVersion" :value="$shown['version']->value"
                                     :target="ShowNotification::PREVIEW_PARTS" data-mh-shows-only operation="previewNotification" :testid="'preview-'.$shown['version']->value">Preview the {{ mb_strtolower(NotificationVersions::name($shown['version'])) }}</x-dropdown.item>
                @endforeach
                <x-dropdown.divider />
                <x-dropdown.header data-testid="savedText">A test uses the saved text</x-dropdown.header>
                @foreach ($versions as $shown)
                    @php
                        $label = 'Send a test of the '.mb_strtolower(NotificationVersions::name($shown['version']));
                    @endphp
                    <x-permitted-action item operation="sendNotificationTest" :label="$label" :testid="'sendTest-'.$shown['version']->value">
                        <form method="post" action="{{ route('admin.notifications.test', ['notificationKey' => $notification->key, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Notifications\ShowNotification::TEST }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $shown['version']->value }}">
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $testKeys[$shown['version']->value] }}">
                            <x-dropdown.item :testid="'sendTest-'.$shown['version']->value" title="Only you get it. It is marked as a test.">{{ $label }}</x-dropdown.item>
                        </form>
                    </x-permitted-action>
                @endforeach
                @if ($switchable)
                    <x-dropdown.divider />
                    @if ($notification->enabled)
                        <x-permitted-action item operation="disableNotification" label="Disable" testid="switchOffForm">
                            <x-confirm-action item id="switchOff" testid="switchOffForm" label="Disable" :title="'Disable '.mb_strtolower($title).'?'" confirm="Disable"
                                              :action="route('admin.notifications.disable', ['notificationKey' => $notification->key, ...$kept])" :target="\App\Http\Controllers\Admin\Notifications\ShowNotification::DETAILS"
                                              :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $notification->etag)">
                                <x-slot:fields>@isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset</x-slot:fields>
                                <p>It is not sent to anyone until it is enabled again.</p>
                                <p class="mb-0 text-secondary">You will be asked to confirm it is you.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @else
                        <x-permitted-action item operation="enableNotification" label="Enable" testid="switchOnForm">
                            <form method="post" action="{{ route('admin.notifications.enable', ['notificationKey' => $notification->key, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Notifications\ShowNotification::DETAILS }}" data-testid="switchOnForm">
                                @csrf
                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $notification->etag)" />
                                @isset($kept[ListUrl::FIELD])<input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">@endisset
                                <x-dropdown.item testid="switchOnForm">Enable</x-dropdown.item>
                            </form>
                        </x-permitted-action>
                    @endif
                @endif
            </x-slot:actions>
        @endif
    </x-record-head>
    <div class="mh-record">
        @foreach (WordingVersion::cases() as $version)
            @include('admin.shared.formRefusal', ['form' => SendNotificationTest::formOf($version), 'asNotice' => true])
        @endforeach
        <div id="notificationDetails" data-mh-part>
            <form id="{{ ShowNotification::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.notifications.change', ['notificationKey' => $notification->key, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Notifications\ShowNotification::DETAILS }}" data-testid="notificationForm">
                @csrf
                <x-record-tag :etag="$etag" />
                @isset($kept[ListUrl::FIELD])
                    <input type="hidden" name="{{ ListUrl::FIELD }}" value="{{ $kept[ListUrl::FIELD] }}">
                @endisset
                @if ($refusal !== null)
                    <div class="mh-record__refusal" data-testid="notificationRefused"><x-refusal :refusal="$refusal" /></div>
                @endif
                <fieldset @disabled(! $textOpen) class="mh-record__fields" data-testid="notificationFields">
                    <x-record-section id="notificationTextSection" title="Text" card testid="sectionText">
                        @if (! $textOpen)
                            <div class="form-hint mb-3" data-testid="notificationNoPermission">{{ NoPermission::WORDS }}</div>
                        @else
                            <p class="form-hint" data-testid="notificationReauthentication">Saving may ask you to confirm it is you.</p>
                        @endif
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
                            <fieldset @class(['mb-4' => ! $loop->last]) data-testid="version">
                                <legend class="h4">{{ NotificationVersions::name($shown['version']) }}</legend>
                                <p class="form-hint" id="carriedBy{{ $loop->index }}">{{ NotificationVersions::carriedBy($shown['channels']) }}</p>
                                @if ($hasSubject)
                                    <input type="hidden" name="drawn[{{ $field }}][subject]" value="{{ $shown['subject'] ?? '' }}">
                                @endif
                                <input type="hidden" name="drawn[{{ $field }}][body]" value="{{ $shown['body'] }}">
                                @if ($hasSubject)
                                    <x-field :field="$subjectField" :id="'subject'.$loop->index" label="Subject" width="long" :value="old($subjectField, $shown['subject'] ?? '')" :error="$subjectAtFault ? $refusal->fields[$subjectField] : null" />
                                @endif
                                <x-field :field="$bodyField" :id="'body'.$loop->index" label="Message" type="textarea" rows="6" :value="old($bodyField, $shown['body'])" :aria-describedby="'carriedBy'.$loop->index" :error="$bodyAtFault ? $bodyMessage : null" />
                            </fieldset>
                        @endforeach
                    </x-record-section>
                    @if ($showDestinations)
                        <x-record-section id="notificationPlacesSection" title="Chat channels" card testid="destinations">
                            <p class="form-hint">A message with personal details cannot go to a channel.</p>
                            <input type="hidden" name="drawn[placeCount]" value="{{ count($destinations) }}">
                            @foreach ($destinations as $drawnRow => $drawnPlace)
                                <input type="hidden" name="drawn[destinations][{{ $drawnRow }}][pluginId]" value="{{ $drawnPlace->pluginId }}">
                                <input type="hidden" name="drawn[destinations][{{ $drawnRow }}][destination]" value="{{ $drawnPlace->destination }}">
                            @endforeach
                            @php
                                // The destinations saved, or the rows the form sent back.
                                $sentRows = old('destinations');
                                $destinationRows = [];
                                if (is_array($sentRows)) {
                                    foreach ($sentRows as $at => $sentRow) {
                                        $sentRow = is_array($sentRow) ? $sentRow : [];
                                        $destinationRows[(int) $at] = ['pluginId' => is_string($sentRow['pluginId'] ?? null) ? $sentRow['pluginId'] : '', 'destination' => is_string($sentRow['destination'] ?? null) ? $sentRow['destination'] : ''];
                                    }
                                } else {
                                    foreach ($destinations as $savedPlace) {
                                        $destinationRows[] = ['pluginId' => $savedPlace->pluginId, 'destination' => $savedPlace->destination];
                                    }
                                }
                            @endphp
                            <x-repeater name="destinations" thing="channel" :rows="$destinationRows" :blank="['pluginId' => '', 'destination' => '']" row="admin.notifications.destinationRow"
                                        :columns="['Chat service' => 'text', 'Channel' => 'text']"
                                        :with="['transports' => $transports, 'refusal' => $refusal]" />
                        </x-record-section>
                    @endif
                </fieldset>
            </form>
        </div>

        <x-record-section id="notificationAboutSection" title="What it is" card testid="definitionSection">
            <dl class="row mb-0" data-testid="definition">
                <dt class="col-sm-5">Group</dt>
                <dd class="col-sm-7">{{ \App\Support\Admin\NotificationGroupSwitch::groupName($notification->group) }}</dd>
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
                <dd class="col-sm-7 mb-0"><code>{{ $notification->key }}</code></dd>
            </dl>
        </x-record-section>

        <div id="notificationPreview" data-mh-part>
            @if ($preview !== null)
                <x-record-section id="notificationPreviewSection" title="Preview" card testid="preview" data-mh-reveal>
                    <p class="text-secondary" data-testid="previewOf">Preview of the {{ mb_strtolower($preview['version'] ?? '') }}, as it would be sent from the text in the form. Nothing was sent and nothing was saved.</p>
                    @if (($preview['subject'] ?? null) !== null)
                        <p><strong>{{ $preview['subject'] }}</strong></p>
                    @endif
                    <pre class="mb-0" tabindex="0">{{ $preview['body'] ?? '' }}</pre>
                </x-record-section>
            @endif
        </div>
    </div>
</x-layouts.admin>
