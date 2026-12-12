{{--
    A piece of hardware's page, which is its form (App\Http\Controllers\Admin\Hardware\ShowHardware, HW-5,
    ACC-24, ADM-1, ADM-16, D317), in one section under its head (<x-record-head>, the part #hardwareHead),
    which stays in view: the way back and stepping ($steps), the piece's name with its status beside it, Save,
    which sends the form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person
    may not change hardware, and More, which holds the piece's acts. A retired piece ($retired) has no form,
    no Save and no More, and says Deleted.

    More: Set up, for a piece that holds no working key, an "are you sure" box that makes its key, drawn
    disabled with its own words where the person may not make an API key, and with "Set the building network
    first" while $buildingNetworkEmpty; for a piece that holds one, Replace key, another such box, and Revoke
    key, which opens the box that reads the key for its tag in the modal, each drawn disabled with its own words
    where the person may not replace or revoke the key, or may not see it. Set up's and Replace key's answers
    show the key once, so each is a whole page of its own (data-mh-page), never drawn into a part. Install update,
    for a piece whose type takes releases and that holds a working key, opens its form in the modal, drawn
    disabled with "Upload a release first" where no release of its type is on file ($releaseOnFile false);
    Unlock opens the Unlock form in the modal for this piece, drawn disabled with the server's reason where it
    cannot be unlocked now and left out for a type with no lock; Lock, while an admin's unlock holds, is an "are
    you sure" box, and it ends that unlock alone (HW-16). Delete is an "are you sure" box that carries the piece's version tag
    (App\Support\Admin\RecordTags). Each is drawn disabled, with the kit's sentence or its own words, where the
    person may not make the call it makes. Every act in More but the two whole pages redraws the head and the
    form (ShowHardware::DETAILS), and the page asks first where the form holds changes not saved
    (public/assets/recordHead.js). A refusal of Set up, Replace key or Delete is said as
    the page's notice; one of a form in the modal is drawn in that form. A refusal of Set up or Replace key that
    names the address of a piece whose key is sent ($sendToFault) also opens that box again, its words beside
    "Its address".

    The part #hardwareDetails holds the form (#hardwareForm, PATCH to admin.hardware.change, acting in place
    and redrawing ShowHardware::DETAILS), with $etag, the piece's version tag as the page read it, or the one
    it was sent with where it comes back refused, the form's refusal, $othersSaved, the line that a later call
    of the save was refused after an earlier one saved, and, in hidden fields, the name, the location
    ($location, as App\Support\Admin\LocationChoice writes it), the types it reads ($reads) and the screen of
    $piece as it stands, so that the save sends only the groups that differ from them
    (App\Http\Controllers\Admin\Hardware\ChangeHardware). Its one section, Details: the card Details holds
    Name; Location, one choice of None and the $places, each area drawn under the one it is inside with its
    tools beneath it, with where it is now chosen, and a place the list does not hold drawn first so it stays
    chosen; Reads (admin.hardware.credentialTypeTicks); Screen, the name of a screen the hardware knows and up
    to $lines named lines, or, for a type that states its layouts ($layouts; null for any other type), one
    select of None, each layout and Web page, with no lines, and Address, the web page's, shown only while Web
    page is chosen (public/assets/formFits.js) and loaded nowhere by this page; for a type that states it draws
    none, no Screen at all. The words of the screen are read by whoever stands near.
    Changing Location or Reads asks the person to confirm it is them, and only where it changed. Reads is drawn
    disabled where the piece reads a type this client does not know, saying so, since the types go whole; a
    save then keeps it. Every group is drawn disabled with the kit's sentence where $fieldsOpen is false, and
    Location also where no $places were read, the place then said in words, so nothing of it is sent. Drawn
    after a refusal of Save, each field holds what was typed.

    Beside it, the card About it, text, with only what the At a glance column does not show: in Status, "In
    use until" the end of the tool session its key holds open, each fault it reports, escaped on one line and
    cut short, and for a legacy piece a red Plain HTTP (SEC-68), with HardwareWords::PLAIN_HTTP_OFF where
    $plainHttpOn, the setting as read, is false, Status left out where there is none of these; the networks
    its key may be used from, where it holds a key the person may see, and otherwise whether it is set up;
    an update pending, with when it was ordered, or one not taken, with its fault; and its hooks, the address
    its own subscription delivers to and when one was last taken. The head says until when it is unlocked,
    and by whom or for which event; what the piece said it shows and since when, from its last report, or
    when it last reported it where the piece is not online (HW-14, HW-15); and, where it reports it, that
    the page it shows is not answering, in its own words. Under it, for a piece whose
    type asks the access check ($activity not null), the card Recent activity (admin.hardware.activityCard).
    The card Settings draws each setting its type states (App\Support\Admin\HardwareSettingFields). A setting
    used only with some choices of another stands in a fieldset marked data-mh-enabled-when
    (public/assets/formFits.js), drawn disabled while that other holds another choice, with words in its hint
    that say when it is used; disabled, it is not sent, and the server takes it as left out.

    Beside the section, the At a glance column (admin.hardware.glance): whether it is in service and when it
    was last seen, and the Summary.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\ApiClient\HardwareState')
@use('App\Http\Controllers\Admin\Hardware\ChangeHardware')
@use('App\Http\Controllers\Admin\Hardware\ListHardware')
@use('App\Http\Controllers\Admin\Hardware\ShowHardware')
@use('App\Support\Admin\HardwareSettingFields')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\KeyNetworks')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Kit\NoPermission')
@php
    $refused = $faults->refusalFor(ChangeHardware::FORM);
    // A refusal of Set up or Replace key that names the address opens its box again with the words beside it.
    $sendToFault = $faults->fieldFor(ShowHardware::ACT_FORM, 'sendTo');
    $typed = $refused !== null && is_array(old()) && old() !== [];
    $sentReads = old(ChangeHardware::READS);
    $ticked = $typed ? (is_array($sentReads) ? array_values(array_filter($sentReads, is_string(...))) : []) : $reads;
    $chosen = $typed ? (string) old('location', '') : $location;
    $listed = $places === null ? [] : array_map(static fn (array $row): string => \App\Support\Admin\LocationChoice::value($row['place']->type, $row['place']->id), $places);
    $names = array_keys($piece->screen->values);
    $texts = array_values($piece->screen->values);
    $whyOff = $fieldsOpen || $retired ? null : NoPermission::WORDS;
    $readsOff = $fieldsOpen ? (ChangeHardware::unknownReads($reads) === [] ? null : HardwareWords::UNKNOWN_READS) : (string) $whyOff;
    $setUp = HardwareWords::hasWorkingKey($piece);
    $lastSeen = HardwareWords::lastSeen($piece, $now);
    $tone = $retired ? 'neutral' : ($piece->state === HardwareState::Online ? 'success' : ($piece->state === HardwareState::Offline ? 'warning' : 'neutral'));
    $act = RecordTags::forForm(request(), ShowHardware::ACT_FORM, $piece->etag);
    $settings = HardwareSettingFields::of($piece);
    $settingValues = HardwareSettingFields::values($piece, $moments);
@endphp
<x-layouts.admin :title="$piece->name">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$piece->name" :steps="$steps" :part="ShowHardware::HEAD" :tone="$tone" :form="$retired ? null : ShowHardware::FORM_ID" :save-why-off="$saveWhyOff"
                   :discard="route('admin.hardware.show', ['hardwareId' => $piece->id, ...$kept])" :redraw="\App\Http\Controllers\Admin\Hardware\ShowHardware::DETAILS" :changed="$faults->form === ChangeHardware::FORM">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="hardwareHeadStatus">{{ HardwareWords::status($piece) }}</x-status>
            @if (HardwareWords::unlocked($piece, $moments->zone()) !== null)
                <x-status tone="warning" data-testid="hardwareHeadUnlocked">{{ HardwareWords::unlocked($piece, $moments->zone()) }}</x-status>
            @endif
            @if (! $retired && HardwareWords::showing($piece, $moments->zone(), $now) !== null)
                <span class="text-secondary" title="{{ $piece->showing?->url }}" data-testid="hardwareHeadShowing">{{ HardwareWords::showing($piece, $moments->zone(), $now) }}</span>
            @endif
            @if (! $retired && HardwareWords::notAnswering($piece) !== null)
                <x-status tone="danger" data-testid="hardwareHeadNotAnswering">{{ HardwareWords::notAnswering($piece) }}</x-status>
            @endif
        </x-slot:line>
        @unless ($retired)
            <x-slot:actions>
                @if (HardwareWords::mayBeSetUp($piece))
                    <x-permitted-action item operation="makeIntegrationKey" label="Set up" testid="setUpHardware" :words="ShowHardware::MAKE_KEYS_NOT_GRANTED">
                        <x-permitted-action item operation="makeIntegrationKey" :when="! $buildingNetworkEmpty" label="Set up" testid="setUpHardware" :words="ShowHardware::NO_BUILDING_NETWORK">
                            @if (HardwareWords::keySent($piece))
                                <x-confirm-action item id="setUpHardware" testid="setUpHardware" label="Set up" :title="'Set up '.$piece->name.'?'" confirm="Send" tone="primary" page :opens="$sendToFault !== null"
                                                  :action="route('admin.hardware.setUp', ['hardwareId' => $piece->id, ...$kept])">
                                    <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                    <x-field field="sendTo" id="setUpSendTo" label="Its address" width="medium" required maxlength="15" placeholder="192.0.2.1" testid="setUpSendTo" :hint="HardwareWords::SEND_HINT" :error="$sendToFault" />
                                    <p class="mb-0">{{ HardwareWords::SEND_WORDS }} You may be asked to confirm it is you.</p>
                                </x-confirm-action>
                            @else
                                <x-confirm-action item id="setUpHardware" testid="setUpHardware" label="Set up" :title="'Set up '.$piece->name.'?'" confirm="Set up" tone="primary" page
                                                  :action="route('admin.hardware.setUp', ['hardwareId' => $piece->id, ...$kept])">
                                    <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                    <p class="mb-0">{{ HardwareWords::typeTypesKey($piece->type) ? 'Its key is shown once, as text, to type into its program on the server host.' : 'Its key is shown once, as text and as a QR code.' }} You may be asked to confirm it is you.</p>
                                </x-confirm-action>
                            @endif
                        </x-permitted-action>
                    </x-permitted-action>
                @endif
                @if ($setUp && $piece->key !== null)
                    <x-permitted-action item operation="replaceIntegrationKey" label="Replace key" testid="replaceHardwareKey" :words="ShowHardware::MANAGE_KEYS_NOT_GRANTED">
                        <x-confirm-action item id="replaceHardwareKey" testid="replaceHardwareKey" label="Replace key" :title="'Set up '.$piece->name.' again?'" confirm="Replace key" tone="primary" page :opens="$sendToFault !== null && HardwareWords::keySent($piece)"
                                          :action="route('admin.hardware.replaceKey', ['hardwareId' => $piece->id, 'integrationKeyId' => $piece->key->id, ...$kept])">
                            <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                            @if (HardwareWords::keySent($piece))
                                <x-field field="sendTo" id="replaceSendTo" label="Its address" width="medium" required maxlength="15" placeholder="192.0.2.1" testid="replaceSendTo" :hint="HardwareWords::SEND_HINT" :error="$sendToFault" />
                                <p class="mb-0">Its key gets a new value, which is sent to it. The old value stops working at once. You may be asked to confirm it is you.</p>
                            @else
                                <p class="mb-0">Its key gets a new value, shown once {{ HardwareWords::typeTypesKey($piece->type) ? 'as text, to type into its program on the server host' : 'as text and as a QR code' }}. The old value stops working at once. You may be asked to confirm it is you.</p>
                            @endif
                        </x-confirm-action>
                    </x-permitted-action>
                    <x-dropdown.item :href="route('admin.hardware.revokeKey', ['hardwareId' => $piece->id, 'integrationKeyId' => $piece->key->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Hardware\ShowHardware::DETAILS" testid="revokeHardwareKey" tone="danger"
                                     operation="revokeIntegrationKey" :words="ShowHardware::MANAGE_KEYS_NOT_GRANTED">Revoke key</x-dropdown.item>
                @elseif ($setUp)
                    {{-- The person may not see the piece's key, so its presses name no key and cannot be pressed. --}}
                    <x-permitted-action item operation="replaceIntegrationKey" :when="false" label="Replace key" testid="replaceHardwareKey" :words="ShowHardware::MANAGE_KEYS_NOT_GRANTED" />
                    <x-permitted-action item operation="revokeIntegrationKey" :when="false" label="Revoke key" testid="revokeHardwareKey" :words="ShowHardware::MANAGE_KEYS_NOT_GRANTED" />
                @endif
                @if (HardwareWords::mayBeUpdated($piece))
                    <x-permitted-action item operation="installHardwareRelease" label="Install update" testid="updateHardware" :words="ListHardware::MANAGE_NOT_GRANTED">
                        <x-dropdown.item :href="route('admin.hardware.update', ['hardwareId' => $piece->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Hardware\ShowHardware::DETAILS" testid="updateHardware"
                                         :when="$releaseOnFile" :words="ShowHardware::UPLOAD_FIRST">Install update</x-dropdown.item>
                    </x-permitted-action>
                @endif
                @if ($piece->cannotUnlockReason !== \App\ApiClient\CannotUnlockReason::NoLatch)
                    <x-permitted-action item operation="unlockHardware" label="Unlock" testid="unlockHardware" :words="ShowHardware::UNLOCK_NOT_HELD">
                        <x-dropdown.item :href="route('admin.hardware.unlockForm', ['hardwareId' => $piece->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Hardware\ShowHardware::DETAILS" testid="unlockHardware"
                                         :when="$piece->cannotUnlockReason === null" :words="$piece->cannotUnlockReason === null ? '' : HardwareWords::cannotUnlock($piece->cannotUnlockReason)">Unlock</x-dropdown.item>
                    </x-permitted-action>
                @endif
                @if ($piece->unlock !== null)
                    <x-permitted-action item operation="lockHardware" label="Lock" testid="lockHardware">
                        <x-confirm-action item id="lockHardware" testid="lockHardware" label="Lock" :title="'Lock '.$piece->name.'?'" confirm="Lock" method="delete" tone="primary"
                                          :target="\App\Http\Controllers\Admin\Hardware\ShowHardware::DETAILS" :action="route('admin.hardware.lock', ['hardwareId' => $piece->id, ...$kept])" :etag="$act">
                            <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                            <p class="mb-0">It locks now. An event that keeps it unlocked still does, until the event's time ends.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                <x-permitted-action item operation="retireHardware" label="Delete" testid="retireHardware">
                    <x-confirm-action item id="retireHardware" testid="retireHardware" label="Delete" :title="'Delete '.$piece->name.'?'" confirm="Delete" method="delete"
                                      :target="\App\Http\Controllers\Admin\Hardware\ShowHardware::DETAILS" :action="route('admin.hardware.retire', ['hardwareId' => $piece->id, ...$kept])" :etag="$act">
                        <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                        <p class="mb-0">It is kept in the history and can no longer be used. It stops working immediately. You may be asked to confirm it is you.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endunless
    </x-record-head>
    <div class="mh-record">
        @include('admin.shared.formRefusal', ['form' => ShowHardware::ACT_FORM, 'asNotice' => true])
        <div id="hardwareDetails" data-mh-part>
            <form id="{{ ShowHardware::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.hardware.change', ['hardwareId' => $piece->id, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Hardware\ShowHardware::DETAILS }}" data-testid="hardwareEditForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @foreach ($kept as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
                @if ($refused !== null)
                    <div class="mh-record__refusal" data-testid="hardwareRefused"><x-refusal :refusal="$refused" /></div>
                @endif
                @if ($othersSaved)
                    <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
                @endif
                <input type="hidden" name="{{ ChangeHardware::DRAWN_NAME }}" value="{{ $piece->name }}">
                <input type="hidden" name="{{ ChangeHardware::DRAWN_LOCATION }}" value="{{ $location }}">
                <input type="hidden" name="{{ ChangeHardware::DRAWN_READS }}" value="{{ implode(' ', $reads) }}">
                <input type="hidden" name="{{ ChangeHardware::DRAWN_SCREEN }}" value="{{ ChangeHardware::screenDrawn($piece->screen->layout, $piece->screen->values, $piece->screen->url) }}">
                <x-record-section id="hardwareDetailsSection" title="Details" testid="sectionDetails">
                    <x-card title="Details" id="hardwareFieldsTitle" testid="hardwareFields">
                        <p class="text-secondary">Its key does not change. Changing its location or what it reads may ask you to confirm it is you.</p>
                        <fieldset class="mb-3" @disabled(! $fieldsOpen) data-testid="hardwareNameGroup">
                            <x-field field="name" id="hardwareEditName" label="Name" width="medium" :value="$typed ? old('name', $piece->name) : $piece->name" :required="$fieldsOpen" maxlength="100" :hint="$whyOff" :error="$refused?->fields['name'] ?? null" />
                        </fieldset>
                        <fieldset class="mb-3" @disabled($places === null) data-testid="hardwareLocationGroup">
                            @if ($places !== null)
                                <x-field field="location" id="hardwareEditLocation" label="Location" type="select" hint="What it opens follows where it is." :error="$refused?->fields['id'] ?? $refused?->fields['type'] ?? null">
                                    @if ($location !== '' && ! in_array($location, $listed, true))
                                        <option value="{{ $location }}" @selected($chosen === $location)>{{ HardwareWords::location($piece) }}</option>
                                    @endif
                                    @include('admin.hardware.whereOptions', ['places' => $places, 'chosen' => $chosen])
                                </x-field>
                            @else
                                <span class="form-label d-block">Location</span>
                                <p class="mb-1" data-testid="hardwareEditLocationWords">{{ HardwareWords::location($piece) }}</p>
                                @unless ($retired)
                                    <div class="form-hint">{{ NoPermission::WORDS }}</div>
                                @endunless
                            @endif
                        </fieldset>
                        <fieldset @disabled($readsOff !== null) data-testid="hardwareReadsGroup">
                            @include('admin.hardware.credentialTypeTicks', ['ticked' => $ticked, 'refused' => $refused, 'idPrefix' => 'hardwareEdit', 'type' => $piece->type instanceof \App\ApiClient\HardwareType ? $piece->type : null])
                            @if ($readsOff !== null && $readsOff !== '')
                                <div class="form-hint mb-3">{{ $readsOff }}</div>
                            @endif
                        </fieldset>
                        @if ($layouts !== [])
                        <fieldset @disabled(! $fieldsOpen) data-testid="hardwareScreenGroup">
                            @if ($layouts !== null)
                                @php($layoutChosen = $typed ? (string) old('layout', '') : ($piece->screen->url !== null ? ChangeHardware::WEB_PAGE : $piece->screen->layout))
                                <x-field field="layout" id="screenLayout" label="Screen" type="select" hint="What it shows. Whoever stands near can read it." :error="$refused?->fields['layout'] ?? $refused?->fields['values'] ?? null">
                                    <option value="" @selected($layoutChosen === '')>{{ HardwareWords::layout('') }}</option>
                                    @foreach ($layouts as $layout)
                                        <option value="{{ $layout->value }}" @selected($layoutChosen === $layout->value)>{{ HardwareWords::layout($layout) }}</option>
                                    @endforeach
                                    <option value="{{ ChangeHardware::WEB_PAGE }}" @selected($layoutChosen === ChangeHardware::WEB_PAGE)>Web page</option>
                                </x-field>
                                <div data-mh-shown-when="layout:{{ ChangeHardware::WEB_PAGE }}" data-testid="screenUrlGroup">
                                    <x-field :field="ChangeHardware::URL" id="screenUrl" label="Address" type="url" width="long" :value="$typed ? (string) old(ChangeHardware::URL, '') : ($piece->screen->url ?? '')" maxlength="2048" placeholder="https://example.org/news"
                                             hint="The web page it shows, beginning with https://. Its key gives that page nothing." :error="$refused?->fields['url'] ?? null" testid="screenUrl" />
                                </div>
                            @else
                                <x-field field="layout" id="screenLayout" label="Screen" width="medium" :value="$typed ? old('layout', '') : $piece->screen->layout" maxlength="32" :error="$refused?->fields['layout'] ?? null"
                                         hint="The name of a screen the hardware knows, such as welcome. Leave it empty, with no lines, for the hardware's default screen." />
                                <fieldset class="mb-3" @if ($refused?->concerns('values')) aria-describedby="screenLinesError" @endif>
                                    <legend class="form-label">Lines</legend>
                                    @for ($line = 0; $line < $lines; $line++)
                                        <x-field-row>
                                            <x-field :field="'lineName'.$line" :id="'lineName'.$line" :label="'Name of line '.($line + 1)" width="medium" hide-label :value="$typed ? old('lineName'.$line, '') : ($names[$line] ?? '')" maxlength="32" placeholder="heading" />
                                            <x-field :field="'lineText'.$line" :id="'lineText'.$line" :label="'Words of line '.($line + 1)" width="long" hide-label :value="$typed ? old('lineText'.$line, '') : ($texts[$line] ?? '')" maxlength="100" />
                                        </x-field-row>
                                    @endfor
                                    <div class="form-hint">The words it shows while it waits. Each line has a name the screen knows, such as heading or note, and up to 100 characters of plain words. Whoever stands near can read them, so nothing about a person and nothing that is a key, a code or a password belongs here.</div>
                                    <x-field-error field="values" id="screenLinesError" />
                                </fieldset>
                            @endif
                            @if ($whyOff !== null)
                                <div class="form-hint mb-3">{{ $whyOff }}</div>
                            @endif
                        </fieldset>
                        @endif
                    </x-card>
                    @if ($settings !== [])
                        <x-card title="Settings" id="hardwareSettingsTitle" testid="hardwareSettings">
                            <input type="hidden" name="{{ HardwareSettingFields::DRAWN }}" value="{{ HardwareSettingFields::drawn($settingValues) }}">
                            <input type="hidden" name="{{ HardwareSettingFields::DRAWN_TYPE }}" value="{{ $piece->type instanceof \App\ApiClient\HardwareType ? $piece->type->value : '' }}">
                            <p class="text-secondary">The hardware reads these with its key, and hears of a change at once.</p>
                            <fieldset @disabled(! $settingsOpen) data-testid="hardwareSettingsGroup">
                                @php($nowValues = $typed ? array_map(static fn (string $name): string => (string) old(HardwareSettingFields::FIELD.'.'.$name, ''), array_combine(array_keys($settingValues), array_keys($settingValues))) : $settingValues)
                                @foreach ($settings as $setting)
                                    @php($field = HardwareSettingFields::FIELD.'.'.$setting['name'])
                                    @php($shown = $typed ? (string) old($field, '') : $settingValues[$setting['name']])
                                    @php($hint = trim($setting['description'].($setting['type'] === 'integer' && $setting['ranges'] !== [] ? ' '.HardwareSettingFields::rangesInWords($setting['ranges']).'.' : '').($setting['nullable'] ? ' Leave it empty for none.' : '').' '.HardwareSettingFields::usedWhenWords($setting, $settings)))
                                    @if ($setting['usedWhen'] !== null)
                                        <fieldset data-mh-enabled-when="{{ HardwareSettingFields::FIELD.'['.$setting['usedWhen']['setting'].']:'.implode(' ', $setting['usedWhen']['choices']) }}" @disabled(! HardwareSettingFields::usedNow($setting, $nowValues)) data-testid="{{ 'hardwareSettingUsed'.$setting['name'] }}">
                                    @endif
                                    @if ($setting['type'] === 'choice')
                                        <x-field :field="$field" :id="'hardwareSetting'.$setting['name']" :label="$setting['label']" type="select" :hint="$hint" :error="$refused?->fields[$field] ?? null" :testid="'hardwareSetting'.$setting['name']">
                                            @if ($setting['nullable'])
                                                <option value="" @selected($shown === '')>None</option>
                                            @endif
                                            @foreach ($setting['choices'] as $choice)
                                                <option value="{{ $choice }}" @selected($shown === $choice)>{{ $setting['choiceLabels'][$choice] ?? \App\Support\Admin\Words::of($choice) }}</option>
                                            @endforeach
                                        </x-field>
                                    @elseif ($setting['type'] === 'hardware')
                                        <x-field :field="$field" :id="'hardwareSetting'.$setting['name']" :label="$setting['label']" type="select" :hint="$hint" :error="$refused?->fields[$field] ?? null" :testid="'hardwareSetting'.$setting['name']">
                                            @if ($setting['nullable'])
                                                <option value="" @selected($shown === '')>None</option>
                                            @endif
                                            @if ($shown !== '' && ! array_key_exists($shown, $hardwareChoices))
                                                <option value="{{ $shown }}" selected>{{ HardwareWords::HARDWARE_NOT_SEEN }}</option>
                                            @endif
                                            @foreach ($hardwareChoices as $choiceId => $choice)
                                                <option value="{{ $choiceId }}" @selected($shown === (string) $choiceId) @disabled($choice['off'] !== null && $shown !== (string) $choiceId)>{{ $choice['label'].($choice['off'] !== null ? ': '.$choice['off'] : '') }}</option>
                                            @endforeach
                                        </x-field>
                                    @elseif ($setting['type'] === 'secret')
                                        <x-field :field="$field" :id="'hardwareSetting'.$setting['name']" :label="$setting['label']" type="password" width="long" :hint="trim($setting['description'].' '.HardwareWords::SECRET_KEPT)" autocomplete="new-password" data-mh-device-secret
                                                 :maxlength="$setting['maxLength']" :error="$refused?->fields[$field] ?? null" :testid="'hardwareSetting'.$setting['name']">
                                            <x-slot:suffix><span class="input-group-text" data-testid="{{ 'hardwareSetting'.$setting['name'].'Set' }}">{{ HardwareSettingFields::secretSet($piece, $setting['name']) ? 'Set' : 'Not set' }}</span></x-slot:suffix>
                                        </x-field>
                                    @else
                                        <x-field :field="$field" :id="'hardwareSetting'.$setting['name']" :label="$setting['label']" :type="match ($setting['type']) { 'integer' => 'number', 'moment' => 'datetime-local', default => 'text' }" :width="match ($setting['type']) { 'integer' => 'short', 'moment' => 'medium', default => 'full' }" :value="$shown" :hint="$hint"
                                                 :required="! $setting['nullable'] && $settingsOpen" :maxlength="$setting['maxLength']" :error="$refused?->fields[$field] ?? null" :testid="'hardwareSetting'.$setting['name']" />
                                    @endif
                                    @if ($setting['usedWhen'] !== null)
                                        </fieldset>
                                    @endif
                                @endforeach
                                @unless ($settingsOpen || $retired)
                                    <div class="form-hint mb-3">{{ NoPermission::WORDS }}</div>
                                @endunless
                            </fieldset>
                            @if (HardwareWords::keySent($piece))
                                <div class="form-hint" data-testid="hardwareSettingsSent">{{ HardwareWords::SETTINGS_SENT }}</div>
                            @endif
                        </x-card>
                    @endif
                    <x-slot:side>
                        @php($session = HardwareWords::session($piece, $moments->zone()))
                        <x-card title="About it" id="hardwareFactsTitle" testid="hardwareFacts">
                            <dl class="mb-0">
                                @if ($session !== null || $piece->faults !== [] || HardwareWords::plainHttp($piece))
                                    <dt>Status</dt>
                                    <dd data-testid="hardwareStatus">
                                        @if ($session !== null)
                                            <div data-testid="hardwareSession">{{ $session }}</div>
                                        @endif
                                        @foreach ($piece->faults as $fault)
                                            <div data-testid="hardwareFault"><x-status tone="danger">Fault</x-status> <span title="{{ HardwareWords::oneLine($fault->text) }}">{{ HardwareWords::faultShown($fault->text) }}</span></div>
                                        @endforeach
                                        @if (HardwareWords::plainHttp($piece))
                                            <div data-testid="hardwarePlainHttp"><x-status tone="danger">Plain HTTP</x-status>@if ($plainHttpOn === false) {{ HardwareWords::PLAIN_HTTP_OFF }}@endif</div>
                                        @endif
                                    </dd>
                                @endif
                                @if ($piece->key !== null)
                                    <dt>Key used from</dt>
                                    <dd data-testid="hardwareKeyNetworks">{{ KeyNetworks::of($piece->key->allowedNetworks)->words() }}</dd>
                                @else
                                    <dt>Key</dt>
                                    <dd data-testid="hardwareKey">{{ $setUp ? 'Set up' : 'None' }}</dd>
                                @endif
                                @if ($piece->release !== null)
                                    <dt>Update</dt>
                                    <dd data-testid="hardwareUpdatePending"><x-status tone="info">Update pending</x-status> To {{ $piece->release->version }}, ordered {{ $moments->show($piece->release->orderedAt) }}</dd>
                                @elseif ($piece->releaseNotTaken?->fault !== null)
                                    <dt>Update</dt>
                                    <dd data-testid="hardwareUpdateNotTaken"><x-status tone="warning">Update to {{ $piece->releaseNotTaken->version }} not taken</x-status>
                                        <div class="form-hint" title="{{ HardwareWords::oneLine($piece->releaseNotTaken->fault) }}">{{ HardwareWords::faultShown($piece->releaseNotTaken->fault) }}</div></dd>
                                @endif
                                <dt>Hooks</dt>
                                <dd class="mb-0" data-testid="hardwareHooks">
                                    @if ($piece->webhookSubscription === null)
                                        None
                                    @else
                                        {{ $piece->webhookSubscription->address ?? 'No address yet: it has not said where it listens' }}
                                        <div class="form-hint" data-testid="hardwareLastDelivery">{{ $piece->webhookSubscription->lastDeliveredAt === null ? 'Nothing delivered yet' : 'Last delivered '.$moments->show($piece->webhookSubscription->lastDeliveredAt) }}</div>
                                        <a href="{{ route('admin.webhookDeliveries', ['webhookSubscriptionId' => $piece->webhookSubscription->id]) }}" data-testid="hardwareDeliveries">Delivery log</a>
                                    @endif
                                </dd>
                            </dl>
                        </x-card>
                        @if ($activity !== null)
                            @include('admin.hardware.activityCard')
                        @endif
                    </x-slot:side>
                </x-record-section>
            </form>
        </div>
        @include('admin.hardware.glance')
    </div>
</x-layouts.admin>
