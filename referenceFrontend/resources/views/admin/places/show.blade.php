{{--
    A tool's page or an area's, which is its form (App\Http\Controllers\Admin\Places\ShowPlace, ACC-29, ACC-12,
    ACC-16, ACC-30, AGE-4, HW-5, ADM-1, D284, D285, D317), and a new one's page ($place null), drawn by this one
    view; $type says which.

    Under its head (<x-record-head>, the part #placeHead), which stays in view: the way back and stepping
    ($steps), the place's name with its status beside it and, for an area inside another, the area it is inside,
    linked to its page where the person may see it; Save, which sends the form, with Discard and "Unsaved
    changes", drawn disabled with $saveWhyOff where the person may not change the place; and More, which holds
    its acts: Stop access here, which opens its form in the modal (admin.places.mark), or Allow access again
    for a mark of its own, behind its "are you sure"; and Delete, behind its "are you sure" for a tool, and for
    an area opening its dialog (admin.places.retire), drawn disabled with $retireWords where moving what is
    inside asks a permission the person lacks. Each is drawn disabled with the kit's sentence where the person
    may not make its call. A deleted place has no Save and no More, and every field is disabled. The head links
    to the sections drawn. The page renews (`renews`): the Requires card's Add and Remove redraw the head and
    the card alone (\App\Http\Controllers\Admin\Places\ShowPlace::REQUIRES), and the open form takes the place's new tag where what it holds is as
    drawn, so what is typed stays; every value Save writes is carried by a field of the form's sections, drawn
    from the place as it stands.

    Everything under the head is the part #placeBody, which Save, Discard and every act in More redraw
    (\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE), the page asking first where the form holds changes not saved, a refusal of an act
    said as the page's notice. The form (#placeForm, PATCH to the place's change route, acting in place) carries
    $etag, the place's version tag as the page read it or as it was sent where it comes back refused, the
    form's refusal, $othersSaved, the line that a later call of the save was refused after an earlier one
    saved, and, in hidden fields, what each group was drawn with ($drawnFacts, $drawnAgeLines, $drawnHours,
    $drawnRequirements), so that the save sends only the groups that differ
    (App\Http\Controllers\Admin\Places\ChangePlace). Its sections:
    - Details: the status, as text; the Name; for a tool its Area, one choice of None and the $areas drawn as
      their tree (in words, disabled with the kit's sentence, where $areas is null), its Session, On and off or
      On only, and its Time limit in minutes; for an area its Inside, Nothing for a building or a site, and its
      own address, left empty to take the address above. The area it is in now, where $areas does not hold it,
      is offered first, so it stays chosen.
    - Access: for an area its Requirements, the rows of admin.certifications.requirementRow offering Agreement
      signed and ID check, the agreement chosen from $agreements, with those of each area above under them as
      text, "From" and that area linked to its page; where the list of agreements was refused
      ($agreementsRefused), the refusal and the area's own in words, and nothing of them is sent. Then the Age
      rules, a row for each band with the three settings as choices, and under a band an area above holds,
      that area's line in force; then for an area its Hours, the rows of admin.shared.hoursRows, with the hours
      of each area above it as text under them. Changing any of the three may ask the person to confirm it is
      them, and only where it changed.
    Every group is drawn disabled with the kit's sentence where $fieldsOpen is false. A refusal of one band, one
    period or one requirement is drawn beside its row; drawn after a refusal, each field holds what was typed.

    After the form, the cards of other records, each in its section: Requires, the certifications it requires
    (admin.certifications.requiresCard), with Add and Remove, and for a tool the requirements it takes from its
    area, read only; for an area, Inside, the areas directly inside it ($inside) and its tools ($areaTools),
    each name a link to its page; Hardware, each piece located there with its status,
    its name a link to its page, where the API gave the person the hardware, and New hardware here, which leads
    to the new hardware's page with this place chosen; for a tool, Sessions (admin.places.sessionsCard, from
    $sessions); for an area, Stewards (admin.places.stewardsCard), where $stewards is given, with $stewardRoles, the
    holdings of roles limited to the area, Add steward and Remove. $now is the moment each piece's last seen is
    counted from. Every address of the page that comes back to it keeps the list it was opened from ($kept).

    A new one's page has the head with Back alone to the list, Create where Save stands, and no More and no
    Discard, and Details, Access, from what a place given nothing reads ($ageLines, each band Alone; for an
    area no requirements and every hour), and Requires, the certifications it requires as a line of pills,
    and for an area a second line of those it marks as required, each drawn disabled with the kit's sentence
    where $accessOpen or $certificationsWhyOff says so, since they are set once it is made; its form is sent as a page (data-mh-page) to the add route with
    $idempotencyKey, and Create can be pressed from the start. Create leads to the new one's page. The page
    loads public/assets/recordHead.js, and for an area formFits.js, which shows each requirement row's
    Agreement for its type.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@inject('access', 'App\Services\Admin\CurrentPerson')
@use('App\ApiClient\HardwareLocationType')
@use('App\ApiClient\RefusalCode')
@use('App\ApiClient\RequirementType')
@use('App\ApiClient\ToolSessionMode')
@use('App\Http\Controllers\Admin\Certifications\RequirementRows')
@use('App\Http\Controllers\Admin\Programs\ProgramWords')
@use('App\Http\Controllers\Admin\Places\ChangePlace')
@use('App\Http\Controllers\Admin\Places\PlaceAct')
@use('App\Http\Controllers\Admin\Places\SavePlace')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\HoursWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\LocationChoice')
@use('App\Support\Admin\PlaceAgeWords')
@use('App\Support\Admin\PlaceWords')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Admin\RequirementWords')
@use('App\Support\Admin\ToolSessionWords')
@use('App\Support\Kit\NoPermission')
@php
    $new = $place === null;
    $tools = $type === HardwareLocationType::Tool;
    $routes = PlaceWords::routes($type);
    $form = SavePlace::FORM;
    $refused = $faults->refusalFor($form);
    $again = $faults->form === $form;
    $retired = ! $new && $place->retired;
    $title = $new ? 'New '.strtolower(PlaceWords::noun($type)) : $place->name;
    $whyOff = $fieldsOpen || $retired ? null : NoPermission::WORDS;
    $areaChosen = (string) ($again ? old('areaId', $place?->area?->id ?? '') : ($place?->area?->id ?? ''));
    $address = $place?->ownAddress();
    $drawnMode = $place?->sessionMode;
    $modeDrawn = $drawnMode instanceof \BackedEnum ? $drawnMode->value : ($drawnMode ?? ToolSessionMode::OnAndOff->value);
    $modeChosen = (string) ($again ? old(SavePlace::SESSION_MODE, $modeDrawn) : $modeDrawn);
    $drawnMinutes = $place?->sessionSeconds === null ? ToolSessionWords::NEW_MINUTES : intdiv($place->sessionSeconds, 60);
    $minutes = $again ? old(SavePlace::SESSION_MINUTES, (string) $drawnMinutes) : (string) $drawnMinutes;
    $minutes = is_scalar($minutes) ? (string) $minutes : '';
    $inArea = $place?->area;
    $unlisted = $inArea !== null && $areas !== null && ! in_array($inArea->id, array_map(static fn (array $row): string => $row['area']->id, $areas), true);
    $sentLines = $again ? old(ChangePlace::AGE_LINES) : null;
    $areaLinks = $access->mayCall('readArea');
    $hasAccess = $new || ($tools ? $place->ageLines !== null : ($place->areaRequirements !== null || $place->ageLines !== null || $place->hours !== null));
    // A new one's Access and certifications are set once it is made, by the calls its change makes.
    $groupsOpen = $new ? $accessOpen : $fieldsOpen;
    $groupsWhyOff = $groupsOpen || $retired ? null : NoPermission::WORDS;
    $bandsShown = $new ? $ageLines : ($place->ageLines ?? []);
    $placeName = $place?->name ?? 'it';
    if (! $new) {
        $sections = ['placeDetailsSection' => 'Details']
            + ($hasAccess ? ['placeAccessSection' => 'Access'] : [])
            + ($place->requirements !== null ? ['placeRequiresSection' => 'Requires'] : [])
            + ($tools ? [] : ['placeInsideSection' => 'Inside'])
            + ['placeHardwareSection' => 'Hardware']
            + ($tools ? ['placeSessionsSection' => 'Sessions'] : [])
            + (! $tools && $stewards !== null ? ['placeStewardsSection' => 'Stewards'] : []);
        $tone = $retired ? 'neutral' : ($place->inService ? 'success' : 'danger');
        $act = RecordTags::forForm(request(), PlaceAct::FORM, $place->etag);
    }
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        {{-- An area's own fields fit their choices. --}}
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($new)
        <x-record-head :title="$title" :steps="$steps" :form="\App\Http\Controllers\Admin\Places\ShowPlace::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="placeHead" :changed="$again"
                       :sections="['placeDetailsSection' => 'Details', 'placeAccessSection' => 'Access', 'placeRequiresSection' => 'Requires']" />
    @else
        <x-record-head :title="$title" :steps="$steps" part="placeHead" :tone="$tone" :form="$retired ? null : \App\Http\Controllers\Admin\Places\ShowPlace::FORM_ID" :save-why-off="$saveWhyOff" :sections="$sections"
                       :discard="route($routes.'show', ['placeId' => $place->id, ...$kept])" :redraw="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE" :changed="$again" renews>
            <x-slot:line>
                <x-status :tone="$tone" data-testid="placeHeadStatus">{{ $retired ? 'Deleted' : ($place->inService ? 'In service' : 'Access stopped') }}</x-status>
                @if (! $tools && $place->area !== null)
                    <span data-testid="placeInside">Inside
                        @if ($tree?->find($place->area->id) !== null)
                            <a href="{{ route($routes.'show', ['placeId' => $place->area->id]) }}">{{ $place->area->name }}</a>
                        @else
                            {{ $place->area->name }}
                        @endif
                    </span>
                @endif
            </x-slot:line>
            @unless ($retired)
                <x-slot:actions>
                    @if ($place->markedHere() && $tools)
                        <x-permitted-action item operation="returnToolToService" label="Allow access again" testid="returnToService">
                            <x-confirm-action item id="returnToService" testid="returnToService" label="Allow access again" :title="'Allow access at '.$place->name.' again?'" confirm="Allow it" method="delete" tone="primary"
                                              :action="route('admin.tools.returnToService', ['placeId' => $place->id, ...$kept])" :target="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE" :etag="$act">
                                <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                <p class="mb-0">Scans there are checked as usual again, unless access is stopped at an area it is inside.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @elseif ($place->markedHere())
                        <x-permitted-action item operation="returnAreaToService" label="Allow access again" testid="returnToService">
                            <x-confirm-action item id="returnToService" testid="returnToService" label="Allow access again" :title="'Allow access at '.$place->name.' again?'" confirm="Allow it" method="delete" tone="primary"
                                              :action="route('admin.areas.returnToService', ['placeId' => $place->id, ...$kept])" :target="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE" :etag="$act">
                                <x-slot:fields>@foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach</x-slot:fields>
                                <p class="mb-0">Scans there are checked as usual again, unless access is stopped at an area it is inside.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @elseif ($tools)
                        <x-dropdown.item :href="route('admin.tools.outOfService', ['placeId' => $place->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE" testid="takeOutOfService" operation="takeToolOutOfService">Stop access here</x-dropdown.item>
                    @else
                        <x-dropdown.item :href="route('admin.areas.outOfService', ['placeId' => $place->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE" testid="takeOutOfService" operation="takeAreaOutOfService">Stop access here</x-dropdown.item>
                    @endif
                    @if ($tools)
                        <x-permitted-action item operation="retireTool" label="Delete" testid="retirePlace">
                            <x-confirm-action item id="retirePlace" testid="retirePlace" label="Delete" :title="'Delete '.$place->name.'?'" confirm="Delete" method="delete"
                                              :action="route('admin.tools.retire', ['placeId' => $place->id, ...$kept])" :target="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE" :etag="$act">
                                <p class="mb-0">It is kept in the history and can no longer be used. Move or delete its hardware first.</p>
                            </x-confirm-action>
                        </x-permitted-action>
                    @else
                        <x-permitted-action item operation="retireArea" :when="$retireWords === null" label="Delete" testid="retirePlace" :words="$retireWords ?? NoPermission::WORDS">
                            <x-dropdown.item :href="route('admin.areas.retire.confirm', ['placeId' => $place->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Places\ShowPlace::WHOLE" testid="retirePlace" tone="danger">Delete</x-dropdown.item>
                        </x-permitted-action>
                    @endif
                </x-slot:actions>
            @endunless
        </x-record-head>
    @endif
    <div class="mh-record" id="placeBody" data-mh-part>
        @unless ($new)
            @include('admin.shared.formRefusal', ['form' => PlaceAct::FORM, 'asNotice' => true])
        @endunless
        <form id="{{ \App\Http\Controllers\Admin\Places\ShowPlace::FORM_ID }}" class="mh-record__form" method="post" data-testid="placeForm"
              @if ($new) action="{{ route($routes.'add') }}" data-mh-page @else action="{{ route($routes.'change', ['placeId' => $place->id, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Places\ShowPlace::WHOLE }}" @endif>
            @csrf
            @if ($new)
                <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            @else
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @foreach ($kept as $field => $value)
                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                @endforeach
            @endif
            @if ($refused !== null)
                <div class="mh-record__refusal" data-testid="placeRefused"><x-refusal :refusal="$refused" /></div>
            @endif
            @if ($othersSaved)
                <x-alert tone="info" data-testid="othersSaved">{{ $othersSaved }}</x-alert>
            @endif
            <x-record-section id="placeDetailsSection" title="Details" card testid="sectionDetails">
                @if ($drawnFacts !== null)
                    <input type="hidden" name="{{ ChangePlace::DRAWN_DETAILS }}" value="{{ $drawnFacts }}">
                @endif
                @unless ($new)
                    <dl class="row mb-3">
                        <dt class="col-5 col-md-3">Status</dt>
                        <dd class="col-7 col-md-9 mb-0" data-testid="placeStatus">@include('admin.places.status', ['place' => $place, 'long' => true])</dd>
                    </dl>
                @endunless
                <fieldset class="mb-0" @disabled(! $fieldsOpen) data-testid="placeOwnFields">
                    @if ($whyOff !== null)
                        <div class="form-hint mb-2" data-testid="placeOwnFieldsNoPermission">{{ $whyOff }}</div>
                    @endif
                    <x-field :form="$form" :faults="$faults" field="name" label="Name" width="medium" :value="$place?->name" :required="$fieldsOpen" :hint="$tools ? 'Such as Laser engraver or Track saw. Name it the way people here call it.' : 'Such as Main building, Wood shop or Wood room. Name it the way people here call it.'" autocomplete="off" />
                    @if ($tools)
                        @if ($areas === null)
                            <fieldset class="mb-3" disabled data-testid="placeAreaGroup">
                                <span class="form-label d-block">Area</span>
                                <p class="mb-1" data-testid="placeAreaWords">{{ $inArea?->name ?? 'None' }}</p>
                                <div class="form-hint">{{ NoPermission::WORDS }}</div>
                            </fieldset>
                        @else
                            <x-field field="areaId" id="placeArea" label="Area" type="select" hint="That area's steward looks after it. With none, only a system admin does." :error="$refused?->fields['areaId'] ?? null">
                                @if ($unlisted)
                                    <option value="{{ $inArea->id }}" @selected($areaChosen === $inArea->id)>{{ $inArea->name }}</option>
                                @endif
                                <option value="" @selected($areaChosen === '')>None</option>
                                @include('admin.places.areaOptions', ['rows' => $areas, 'chosen' => $areaChosen])
                            </x-field>
                        @endif
                        <x-choices class="mb-3" data-testid="placeSessionFields" :name="SavePlace::SESSION_MODE" id="placeSessionMode" label="Session" stacked :hide-label="false" :value="$modeChosen" testid="placeSessionMode"
                                   :choices="[ToolSessionMode::OnAndOff->value => 'On and off', ToolSessionMode::OnOnly->value => 'On only']" :error="$refused?->fields['sessionMode'] ?? null" />
                        <x-field :field="SavePlace::SESSION_MINUTES" id="placeSessionMinutes" label="Time limit" type="number" width="short" :min="ToolSessionWords::LEAST_MINUTES" :max="ToolSessionWords::MOST_MINUTES" step="1" inputmode="numeric" :value="$minutes"
                                 hint="On and off: the member scans off or presses Done. On only: it switches off by itself; scanning again starts the time over." :error="$refused?->fields[SavePlace::SESSION_SECONDS] ?? null">
                            <x-slot:suffix><span class="input-group-text">minutes</span></x-slot:suffix>
                        </x-field>
                    @else
                        <input type="hidden" name="drawnAreaId" value="{{ $inArea?->id ?? '' }}">
                        <x-field field="areaId" id="placeInsideChoice" label="Inside" type="select" hint="That area's steward looks after this one too." :error="$refused?->fields['parentId'] ?? null">
                            @if ($unlisted)
                                <option value="{{ $inArea->id }}" @selected($areaChosen === $inArea->id)>{{ $inArea->name }}</option>
                            @endif
                            <option value="" @selected($areaChosen === '')>Nothing: a building or a site</option>
                            @include('admin.places.areaOptions', ['rows' => $areas ?? [], 'chosen' => $areaChosen])
                        </x-field>
                        <fieldset class="mb-0" data-testid="placeAddressFields">
                            <legend class="form-label">Address</legend>
                            <p class="form-hint">Leave empty to use the address of the area it is inside.</p>
                            @for ($line = 0; $line < SavePlace::ADDRESS_LINES; $line++)
                                <x-field :form="$form" :faults="$faults" :field="'address.lines.'.$line" :name="'address[lines]['.$line.']'" :label="'Address line '.($line + 1)" width="long" :value="$address->lines[$line] ?? ''" autocomplete="off" />
                            @endfor
                            <x-field-row>
                                <x-field :form="$form" :faults="$faults" field="address.city" label="City" width="medium" :value="$address?->city ?? ''" autocomplete="off" />
                                <x-field :form="$form" :faults="$faults" field="address.region" label="State or region" width="short" :value="$address?->region ?? ''" autocomplete="off" />
                                <x-field :form="$form" :faults="$faults" field="address.postalCode" label="Postal code" width="short" :value="$address?->postalCode ?? ''" autocomplete="off" />
                            </x-field-row>
                            <x-field :form="$form" :faults="$faults" field="address.country" label="Country" width="short" :value="$address?->country ?? ''" hint="Two letters, such as US." autocomplete="off" />
                        </fieldset>
                    @endif
                </fieldset>
            </x-record-section>
            @if ($hasAccess)
                <x-record-section id="placeAccessSection" title="Access" testid="sectionAccess">
                    @if ($groupsOpen)
                        <p class="form-hint" data-testid="placeAccessHint">Changing its {{ $tools ? 'age rules' : 'requirements, age rules or hours' }} may ask you to confirm it is you.@unless ($tools) Each holds for every tool and area inside {{ $placeName }}.@endunless</p>
                    @endif
                    @if (! $tools && ($new || $place->areaRequirements !== null))
                        @php
                            $listFault = $faults->fieldFor($form, RequirementRows::FIELD);
                            $sentRows = old(RequirementRows::FIELD);
                            $rows = RequirementRows::rows($ownRequirements, $again && is_array($sentRows), is_array($sentRows) ? $sentRows : []);
                            $fromAbove = $new ? [] : array_values(array_filter($place->areaRequirements ?? [], static fn ($requirement): bool => $requirement->from !== null));
                        @endphp
                        <x-card title="Requirements" id="placeRequirementsTitle" testid="areaRequirements" :level="3">
                            <fieldset class="mb-0" @disabled(! $groupsOpen) data-testid="areaRequirementsField">
                                <legend class="visually-hidden">Requirements</legend>
                                <p class="form-hint mt-0">What a person must have to be in {{ $placeName }} or to use anything inside it.</p>
                                @if ($groupsWhyOff !== null)
                                    <div class="form-hint mb-2" data-testid="areaRequirementsNoPermission">{{ $groupsWhyOff }}</div>
                                @endif
                                @if ($agreementsRefused !== null)
                                    <x-refusal :refusal="$agreementsRefused" />
                                    <ul class="list-unstyled mb-2 mt-2">
                                        @forelse ($ownRequirements as $requirement)
                                            <li data-testid="ownAreaRequirement">{{ RequirementWords::type($requirement->type) }}@if ($requirement->document !== null): {{ $requirement->document->title }}@endif</li>
                                        @empty
                                            <li data-testid="areaRequirementsNone">None</li>
                                        @endforelse
                                    </ul>
                                @else
                                    @if ($refused?->knownCode() === RefusalCode::ChangedSinceRead)
                                        <p data-testid="requirementsNow">Current requirements: {{ $ownRequirements === [] ? 'none' : implode('; ', array_map(static fn ($requirement): string => RequirementWords::type($requirement->type).($requirement->document !== null ? ': '.$requirement->document->title : ''), $ownRequirements)) }}.</p>
                                    @endif
                                    @if ($drawnRequirements !== null)
                                        <input type="hidden" name="{{ ChangePlace::DRAWN_REQUIREMENTS }}" value="{{ $drawnRequirements }}">
                                    @endif
                                    @if ($listFault !== null)
                                        <div class="invalid-feedback d-block mb-2" id="{{ $form }}-requirements-error">{{ $listFault }}</div>
                                    @endif
                                    <x-repeater :name="RequirementRows::FIELD" thing="requirement" :rows="$rows" :blank="RequirementRows::BLANK" row="admin.certifications.requirementRow" testid="requirementRow"
                                                :with="['form' => $form, 'faults' => $faults, 'agreements' => $agreements, 'types' => [RequirementType::Agreement, RequirementType::IdentityCheck]]" />
                                @endif
                                @foreach ($fromAbove as $requirement)
                                    <div class="mb-1" data-testid="areaRequirementFromAbove">
                                        {{ RequirementWords::type($requirement->type) }}@if ($requirement->document !== null):
                                            <a href="{{ route('admin.documents.show', ['documentId' => $requirement->document->id]) }}">{{ $requirement->document->title }}</a>@endif.
                                        <span class="form-hint" data-testid="areaRequirementFrom">From
                                            @if ($areaLinks)
                                                <a href="{{ route('admin.areas.show', ['placeId' => $requirement->from->id]) }}">{{ $requirement->from->name }}</a>
                                            @else
                                                {{ $requirement->from->name }}
                                            @endif
                                        </span>
                                    </div>
                                @endforeach
                                <div class="form-hint" data-testid="areaRequirementsRule">{{ RequirementWords::AREA_RULE }}</div>
                            </fieldset>
                        </x-card>
                    @endif
                    @if ($drawnAgeLines !== null)
                        <x-card title="Age rules" id="placeAgeRulesTitle" testid="placeAgeRules" :level="3">
                            <fieldset class="mb-0" @disabled(! $groupsOpen) data-testid="placeAgeLinesGroup">
                                <legend class="visually-hidden">Age rules</legend>
                                @if ($groupsWhyOff !== null)
                                    <div class="form-hint mb-2" data-testid="placeAgeLinesNoPermission">{{ $groupsWhyOff }}</div>
                                @endif
                                @if (PlaceAgeWords::everyAgeAlone($bandsShown))
                                    <p class="form-hint mt-0" data-testid="everyAgeAlone">Every age is let in by themselves.</p>
                                @endif
                                <input type="hidden" name="{{ ChangePlace::DRAWN_AGE_LINES }}" value="{{ $drawnAgeLines }}">
                                @if ($refused?->knownCode() === RefusalCode::ChangedSinceRead)
                                    <p data-testid="ageLinesNow">Current age rules: {{ implode('; ', array_map(static fn ($band): string => ProgramWords::band($band->fromAge, $band->untilAge).': '.PlaceAgeWords::inForce($band->line), $bandsShown)) }}.</p>
                                @endif
                                @foreach ($bandsShown as $band)
                                    @php
                                        $at = $band->fromAge;
                                        $chosen = is_array($sentLines) && is_string($sentLines[$at][ChangePlace::LINE] ?? null) ? $sentLines[$at][ChangePlace::LINE] : PlaceAgeWords::value($band->line);
                                        $fault = $faults->fieldFor($form, ChangePlace::AGE_LINES.'.'.$at.'.fromAge') ?? $faults->fieldFor($form, ChangePlace::AGE_LINES.'.'.$at.'.'.ChangePlace::LINE);
                                        $bandName = ProgramWords::band($band->fromAge, $band->untilAge);
                                    @endphp
                                    <div class="mb-3" data-testid="ageLineRow">
                                        <div class="form-label" aria-hidden="true">{{ $bandName }}</div>
                                        <x-choices :name="ChangePlace::AGE_LINES.'['.$at.']['.ChangePlace::LINE.']'" :id="$form.'-band-'.$at" :label="$bandName" :choices="PlaceAgeWords::CHOICES" :value="$chosen" stacked data-testid="ageLineChoices" />
                                        @if ($band->lineInForceFrom !== null)
                                            <div class="form-hint" data-testid="ageLineFromAbove">
                                                @if ($areaLinks)
                                                    <a href="{{ route('admin.areas.show', ['placeId' => $band->lineInForceFrom->id]) }}">{{ $band->lineInForceFrom->name }}</a>
                                                @else
                                                    {{ $band->lineInForceFrom->name }}
                                                @endif
                                                sets “{{ PlaceAgeWords::inForce($band->lineInForce) }}” for this age, which holds here whatever is chosen.</div>
                                        @endif
                                        @if ($fault !== null)
                                            <div class="invalid-feedback d-block" data-testid="ageLineFault">{{ $fault }}</div>
                                        @endif
                                    </div>
                                @endforeach
                            </fieldset>
                        </x-card>
                    @endif
                    @if (! $tools && $drawnHours !== null)
                        <x-card title="Hours" id="placeHoursTitle" testid="placeHours" :level="3">
                            <fieldset class="mb-0" @disabled(! $groupsOpen) data-testid="placeHoursGroup">
                                <legend class="visually-hidden">Hours</legend>
                                @if ($groupsWhyOff !== null)
                                    <div class="form-hint mb-2" data-testid="placeHoursNoPermission">{{ $groupsWhyOff }}</div>
                                @endif
                                <input type="hidden" name="{{ ChangePlace::DRAWN_HOURS }}" value="{{ $drawnHours }}">
                                @if ($refused?->knownCode() === RefusalCode::ChangedSinceRead)
                                    <p data-testid="hoursNow">Current hours: {{ ($place?->hours ?? []) === [] ? 'every hour' : implode('; ', array_map(HoursWords::period(...), $place->hours)) }}.</p>
                                @endif
                                @include('admin.shared.hoursRows', ['form' => $form, 'periods' => $place?->hours ?? []])
                                @foreach ($place?->hoursAbove ?? [] as $above)
                                    <div class="mt-3" data-testid="hoursAbove">
                                        <div class="fw-bold">Also limited by
                                            @if ($areaLinks)
                                                <a href="{{ route('admin.areas.show', ['placeId' => $above->area->id]) }}">{{ $above->area->name }}</a>:
                                            @else
                                                {{ $above->area->name }}:
                                            @endif
                                        </div>
                                        <ul class="list-unstyled mb-0">
                                            @foreach ($above->hours as $period)
                                                <li data-testid="hoursAbovePeriod">{{ HoursWords::period($period) }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endforeach
                                <p class="form-hint mt-3 mb-0">These hours hold for members. A class's registration and a session pass keep to the class's times.</p>
                            </fieldset>
                        </x-card>
                    @endif
                </x-record-section>
            @endif
            @if ($new)
                {{-- The certifications it requires, a card of its own on its page, set once it is made. --}}
                <x-record-section id="placeRequiresSection" title="Requires" card testid="sectionRequires">
                    <fieldset class="mb-0" @disabled(! $groupsOpen) data-testid="newPlaceRequires">
                        <legend class="visually-hidden">Requires</legend>
                        <x-pills-field :form="$form" :faults="$faults" :field="SavePlace::CERTIFICATIONS" :name="SavePlace::CERTIFICATIONS" :label="$tools ? 'Certifications' : 'Certifications that let a person in'" :search="route('admin.picks.certifications')" add-label="+ Add a certification"
                                       :no-permission="$certificationsWhyOff !== null" :hint="$tools ? 'A person must hold each one to use it.' : 'A person who holds one, or one attached to a tool or an area inside it, may come in.'" testid="newPlaceCertifications" />
                        @unless ($tools)
                            <x-pills-field :form="$form" :faults="$faults" :field="SavePlace::REQUIRED_CERTIFICATIONS" :name="SavePlace::REQUIRED_CERTIFICATIONS" label="Required certifications" :search="route('admin.picks.certifications')" add-label="+ Add a certification"
                                           :no-permission="$certificationsWhyOff !== null" hint="Nobody enters it or uses anything inside it without each one. Meant for the building." testid="newPlaceRequiredCertifications" />
                        @endunless
                    </fieldset>
                </x-record-section>
            @endif
        </form>
        @unless ($new)
            @if ($place->requirements !== null)
                <x-record-section id="placeRequiresSection" title="Requires" testid="sectionRequires">
                    @include('admin.certifications.requiresCard', ['place' => $place, 'kept' => $kept])
                </x-record-section>
            @else
                @include('admin.certifications.requiresCard', ['place' => $place, 'kept' => $kept])
            @endif
            @unless ($tools)
                <x-record-section id="placeInsideSection" title="Inside" testid="sectionInside">
                    <x-card title="Areas inside" id="placeInsideAreas" flush testid="placeInsideAreas" :level="3">
                        @if ($inside === [])
                            <x-empty testid="noAreasInside">No area is inside this one.</x-empty>
                        @else
                            <x-table label="Areas inside" :headings="['Name', 'Status']">
                                @foreach ($inside as $one)
                                    <tr data-testid="areaInside">
                                        <td><a href="{{ route($routes.'show', ['placeId' => $one->id]) }}">{{ $one->name }}</a></td>
                                        <td>@include('admin.places.status', ['place' => $one])</td>
                                    </tr>
                                @endforeach
                            </x-table>
                        @endif
                    </x-card>
                    <x-card title="Tools" id="placeTools" flush testid="placeTools" :level="3">
                        @if ($areaTools === [])
                            <x-empty testid="noToolsHere">No tool is in this area.</x-empty>
                        @else
                            <x-table label="Tools" :headings="['Name', 'Status']">
                                @foreach ($areaTools as $tool)
                                    <tr data-testid="toolHere">
                                        <td><a href="{{ route('admin.tools.show', ['placeId' => $tool->id]) }}">{{ $tool->name }}</a></td>
                                        <td>@include('admin.places.status', ['place' => $tool])</td>
                                    </tr>
                                @endforeach
                            </x-table>
                        @endif
                    </x-card>
                </x-record-section>
            @endunless
            <x-record-section id="placeHardwareSection" title="Hardware" testid="sectionHardware">
                <x-card title="Located here" id="placeHardware" flush testid="placeHardware" :level="3">
                    @if ($place->hardware === null)
                        <x-empty testid="hardwareNotShown">You may not see the hardware here.</x-empty>
                    @elseif ($place->hardware === [])
                        <x-empty testid="noHardwareHere">No hardware is located here yet.</x-empty>
                    @else
                        <x-table label="Hardware here" :headings="['Name', 'Type', 'Status']">
                            @foreach ($place->hardware as $piece)
                                @php($lastSeen = HardwareWords::lastSeen($piece, $now))
                                <tr data-testid="hardwareHere">
                                    <td><a href="{{ route('admin.hardware.show', ['hardwareId' => $piece->id]) }}" data-testid="hardwareHereName">{{ $piece->name }}</a></td>
                                    <td>{{ HardwareWords::type($piece->type) }}</td>
                                    <td>
                                        {{ HardwareWords::status($piece) }}
                                        @php($session = HardwareWords::session($piece, $moments->zone()))
                                        @if ($session !== null)
                                            <div data-testid="hardwareSession">{{ $session }}</div>
                                        @endif
                                        @php($unlocked = HardwareWords::unlocked($piece, $moments->zone()))
                                        @if ($unlocked !== null)
                                            <div><x-status tone="warning" data-testid="hardwareHereUnlocked">{{ $unlocked }}</x-status></div>
                                        @endif
                                        @if ($lastSeen !== null)
                                            <div class="form-hint">{{ $lastSeen }}</div>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @if (! $retired)
                        <div class="card-footer">
                            <x-button variant="primary" :href="route('admin.hardware.new', ['location' => LocationChoice::value($place->type, $place->id)])" testid="addHardwareHere" operation="addHardware">New hardware here</x-button>
                        </div>
                    @endif
                </x-card>
            </x-record-section>
            @if ($tools)
                <x-record-section id="placeSessionsSection" title="Sessions" testid="sectionSessions">
                    @include('admin.places.sessionsCard', ['place' => $place, 'sessions' => $sessions, 'kept' => $kept])
                </x-record-section>
            @elseif ($stewards !== null)
                <x-record-section id="placeStewardsSection" title="Stewards" testid="sectionStewards">
                    @include('admin.places.stewardsCard', ['place' => $place, 'stewards' => $stewards, 'stewardRoles' => $stewardRoles, 'kept' => $kept])
                </x-record-section>
            @endif
        @endunless
    </div>
</x-layouts.admin>
