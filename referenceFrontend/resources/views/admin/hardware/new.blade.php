{{--
    A new piece of hardware's page (App\Http\Controllers\Admin\Hardware\ShowAddHardware, D317), under the
    record head (<x-record-head>, the part #hardwareHead) with Back alone to the Hardware page ($steps), Create
    where Save stands, drawn disabled with $saveWhyOff where the person may not add hardware, and no More and no
    Discard. Its form (#hardwareForm, sent as a page to admin.hardware.add with $idempotencyKey, so a second
    press adds nothing more) is one section, Details, as on the piece's page: the card Details, with its name,
    its type ($types, each named in words), Reads, which ticks the types of credential it reads,
    AddHardware::STARTING_TICKS to start, sent only where the person changed them, and Location, one choice of
    the $places, each area drawn under the one it is inside with its tools beneath it, or none, with $location
    chosen to start with where a tool's or an area's page opened it. A tick and a place that the type chosen
    does not fit are disabled while it is chosen, as a legacy reader reads access cards alone and is located at
    an area alone. Then its Screen, as its type takes one: for a type that states its layouts one select of
    None, each layout and Web page, with Address while Web page is chosen; for a type that states none the name
    of a screen and its lines; for a type that draws none, nothing. Beside it, for each type that states
    settings, the card Settings (admin.hardware.settingsFields), each at the default its type states. Each
    type's Screen and Settings stand in a part shown and sent only while that type is chosen
    (public/assets/formFits.js), each drawn disabled with the kit's sentence where $screenOpen or
    $settingsOpen is false. With script off they stand for the type the page was drawn with, and Show this
    type's screen and settings under Type (AddHardware::SHOW_TYPE) draws the page again for the type chosen,
    saving nothing and keeping what was typed but a secret. After a refusal what was typed is drawn again.
--}}
@use('App\ApiClient\HardwareType')
@use('App\Http\Controllers\Admin\Hardware\AddHardware')
@use('App\Http\Controllers\Admin\Hardware\ChangeHardware')
@use('App\Support\Admin\HardwareSettingFields')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
@php
    $refused = $faults->refusalFor(AddHardware::FORM);
    $typed = $faults->form === AddHardware::FORM;
    $chosen = (string) old('type', $types[0]->value);
    $at = (string) old('location', $location);
    $sent = old(ChangeHardware::READS);
    $reads = old('name') !== null
        ? (is_array($sent) ? array_values(array_filter($sent, is_string(...))) : [])
        : AddHardware::STARTING_TICKS;
    // The types by the Screen each takes: a list of layouts of its own, any name with lines, or none.
    $byLayouts = array_values(array_filter($types, static fn (HardwareType $type): bool => $type->layouts() !== null && $type->layouts() !== []));
    $anyLayout = array_map(static fn (HardwareType $type): string => $type->value, array_values(array_filter($types, static fn (HardwareType $type): bool => $type->layouts() === null)));
    $screenWhyOff = $saveWhyOff ?? ($screenOpen ? null : NoPermission::WORDS);
    $layoutChosen = $typed ? (string) old('layout', '') : '';
@endphp
<x-layouts.admin title="New hardware">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head title="New hardware" :steps="$steps" form="hardwareForm" save="Create" :save-why-off="$saveWhyOff" part="hardwareHead" :changed="$typed" />
    <div class="mh-record">
        <form id="hardwareForm" class="mh-record__form" method="post" action="{{ route('admin.hardware.add') }}" data-mh-page data-testid="hardwareForm">
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <input type="hidden" name="{{ ChangeHardware::DRAWN_SCREEN }}" value="{{ ChangeHardware::screenDrawn('', [], null) }}">
            @if ($refused !== null)
                <div class="mh-record__refusal" data-testid="hardwareRefused"><x-refusal :refusal="$refused" /></div>
            @endif
            <x-record-section id="hardwareDetailsSection" title="Details" testid="sectionDetails">
                <x-card title="Details" id="hardwareFieldsTitle" testid="hardwareFields">
                    <p class="text-secondary" data-testid="hardwareLine">You may be asked to confirm it is you. Once it is created, Set up on its page gives it its key.</p>
                    <fieldset @disabled($saveWhyOff !== null) data-testid="hardwareOwnFields">
                        @if ($saveWhyOff !== null)
                            <div class="form-hint mb-3">{{ $saveWhyOff }}</div>
                        @endif
                        <x-field field="name" id="hardwareName" label="Name" width="medium" :value="old('name', '')" required maxlength="100" :error="$refused?->fields['name'] ?? null" hint="What people call it, such as Laser 1 or Front door." />
                        <x-choices class="mb-3" name="type" id="hardwareType" label="Type" required stacked :hide-label="false" :value="$chosen"
                                   :choices="collect($types)->mapWithKeys(static fn (HardwareType $type): array => [$type->value => HardwareWords::type($type)])->all()" :error="$refused?->fields['type'] ?? null" />
                        <noscript>
                            <div class="mb-3">
                                <x-button small :name="AddHardware::SHOW_TYPE" value="1" formnovalidate testid="hardwareTypeShow">Show this type's screen and settings</x-button>
                            </div>
                        </noscript>
                        @include('admin.hardware.credentialTypeTicks', ['ticked' => $reads, 'refused' => $refused, 'idPrefix' => 'hardware', 'typeChosen' => $chosen])
                        <x-field field="location" id="hardwareLocation" label="Location" type="select" hint="The area it is in, or the tool it is on. It can be moved later." :error="$refused?->fields['location.id'] ?? null">
                            @include('admin.hardware.whereOptions', ['places' => $places, 'chosen' => $at, 'fitType' => true, 'typeChosen' => $chosen])
                        </x-field>
                    </fieldset>
                    @foreach ($byLayouts as $layoutType)
                        <x-fits as="fieldset" :when="'type:'.$layoutType->value" :enabled-when="$screenWhyOff === null ? 'type:'.$layoutType->value : null" :disabled="$screenWhyOff !== null" :current="$chosen" :data-testid="'newHardwareScreen'.$layoutType->value">
                            <x-field field="layout" :id="'screenLayout'.$layoutType->value" label="Screen" type="select" hint="What it shows. Whoever stands near can read it." :error="$refused?->fields['layout'] ?? $refused?->fields['values'] ?? null">
                                <option value="" @selected($layoutChosen === '')>{{ HardwareWords::layout('') }}</option>
                                @foreach ($layoutType->layouts() ?? [] as $layout)
                                    <option value="{{ $layout->value }}" @selected($layoutChosen === $layout->value)>{{ HardwareWords::layout($layout) }}</option>
                                @endforeach
                                <option value="{{ ChangeHardware::WEB_PAGE }}" @selected($layoutChosen === ChangeHardware::WEB_PAGE)>Web page</option>
                            </x-field>
                            <x-fits :when="'layout:'.ChangeHardware::WEB_PAGE" :current="$layoutChosen">
                                <x-field :field="ChangeHardware::URL" :id="'screenUrl'.$layoutType->value" label="Address" type="url" width="long" :value="$typed ? (string) old(ChangeHardware::URL, '') : ''" maxlength="2048" placeholder="https://example.org/news"
                                         hint="The web page it shows, beginning with https://. Its key gives that page nothing." :error="$refused?->fields['url'] ?? null" />
                            </x-fits>
                            @if ($screenWhyOff !== null)
                                <div class="form-hint mb-3">{{ $screenWhyOff }}</div>
                            @endif
                        </x-fits>
                    @endforeach
                    @if ($anyLayout !== [])
                        <x-fits as="fieldset" :when="'type:'.implode(' ', $anyLayout)" :enabled-when="$screenWhyOff === null ? 'type:'.implode(' ', $anyLayout) : null" :disabled="$screenWhyOff !== null" :current="$chosen" data-testid="newHardwareScreen">
                            <x-field field="layout" id="screenLayout" label="Screen" width="medium" :value="$layoutChosen" maxlength="32" :error="$refused?->fields['layout'] ?? null"
                                     hint="The name of a screen the hardware knows, such as welcome. Leave it empty, with no lines, for the hardware's default screen." />
                            <fieldset class="mb-3">
                                <legend class="form-label">Lines</legend>
                                @for ($line = 0; $line < ChangeHardware::MOST_LINES; $line++)
                                    <x-field-row>
                                        <x-field :field="'lineName'.$line" :id="'lineName'.$line" :label="'Name of line '.($line + 1)" width="medium" hide-label :value="$typed ? old('lineName'.$line, '') : ''" maxlength="32" placeholder="heading" />
                                        <x-field :field="'lineText'.$line" :id="'lineText'.$line" :label="'Words of line '.($line + 1)" width="long" hide-label :value="$typed ? old('lineText'.$line, '') : ''" maxlength="100" />
                                    </x-field-row>
                                @endfor
                                <div class="form-hint">The words it shows while it waits. Each line has a name the screen knows, such as heading or note, and up to 100 characters of plain words. Whoever stands near can read them, so nothing about a person and nothing that is a key, a code or a password belongs here.</div>
                            </fieldset>
                            @if ($screenWhyOff !== null)
                                <div class="form-hint mb-3">{{ $screenWhyOff }}</div>
                            @endif
                        </x-fits>
                    @endif
                </x-card>
                @foreach ($types as $settingsType)
                    @if (HardwareSettingFields::ofType($settingsType) !== [])
                        <x-fits as="fieldset" :when="'type:'.$settingsType->value" :enabled-when="'type:'.$settingsType->value" :current="$chosen" :data-testid="'newHardwareSettings'.$settingsType->value">
                            <x-card title="Settings" :id="'hardwareSettingsTitle'.$settingsType->value" testid="hardwareSettings">
                                <input type="hidden" name="{{ HardwareSettingFields::DRAWN }}" value="{{ HardwareSettingFields::drawn(HardwareSettingFields::defaults($settingsType)) }}">
                                <input type="hidden" name="{{ HardwareSettingFields::DRAWN_TYPE }}" value="{{ $settingsType->value }}">
                                <p class="text-secondary">The hardware reads these with its key once it is set up.</p>
                                @include('admin.hardware.settingsFields', ['settings' => HardwareSettingFields::ofType($settingsType), 'settingValues' => HardwareSettingFields::defaults($settingsType), 'typed' => $typed && old(HardwareSettingFields::DRAWN_TYPE) === $settingsType->value, 'refused' => $refused,
                                    'hardwareChoices' => $hardwareChoices, 'settingsOpen' => $settingsOpen, 'retired' => false, 'secretsSet' => [], 'idPrefix' => 'hardwareSetting'.$settingsType->value])
                            </x-card>
                        </x-fits>
                    @endif
                @endforeach
            </x-record-section>
        </form>
    </div>
</x-layouts.admin>
