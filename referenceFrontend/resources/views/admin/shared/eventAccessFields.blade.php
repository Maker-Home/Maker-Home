{{--
    What a registration lets its holder into (EVT-34), the one set of fields of an event's page
    (admin/events/show.blade.php) and of the course form (admin/courses/fields.blade.php), all under the
    group App\Support\Admin\Events\EventAccessFields::GROUP, which reads them. $accessForm is the form's name
    on its page, as its refusal names it; $accessPrefix what comes before the group's fields in the
    operation's body ('access.' for an event and a course), so a refusal's field is drawn at its
    place; $access what is set now as the server answered it, or null for a new course; $accessChoices
    what App\Http\Controllers\Admin\Events\EventAccessChoices offers; $accessDrawn whether the form carries
    what it drew, so a change sends the group only where it differs; $accessNote, where given, a
    line the form says under the fields (the course's: classes already scheduled keep their access).

    Doors: a tick for each area, stepped in as the Areas tree is, each place kept together with the areas
    inside it where the list stands in columns (.mh-options). Tools: a tick for each tool, and beside
    each ticked one a tick "Waits for an instructor", ticked to start with for a tool not set yet; with
    script on it is shown only while its tool is ticked (public/assets/formFits.js), and a tool kept switched
    on for anyone (EVT-39), a tick "Keep switched on" and "for" hours and minutes, carried and refused as a
    door's unlock is. Under each list the
    server's limit. A list the admin may not see is drawn disabled with the kit's sentence, and the places
    it already names are carried as they are, so they are sent unchanged. A retired place still set is
    drawn ticked with "(retired)" after its name, and its list says to untick it to save. Then the window,
    in whole minutes from 0 to 120, each field carrying the seconds it was drawn from, so one left as drawn
    sends those seconds exactly; and whether outside doors wait for an instructor.

    Under each door, a door kept unlocked by itself (EVT-39): a tick "Keep unlocked", "for" hours and
    minutes, and the hint that says from when, up to the limit readOrganization answers
    ($accessChoices['unlockLimit']), and that anyone can walk in, unrecorded; with script on it is shown
    only while its door is ticked. A door set is drawn ticked with its time; one not set unticked, with the
    time it starts at ($accessChoices['unlockStart']). Each pair carries the seconds it was drawn from, as
    the window does. Where the doors' list is drawn disabled, each door's unlock is drawn disabled with it
    and carried as it is. A refusal at a door's unlock is drawn under its line. After a refused save
    every field is drawn as it was sent, and a refusal that names a place is drawn at that place in the
    server's words; where the form goes on carrying the tag it was sent with
    (App\Support\Admin\RecordTags::keptFromSending()), what the group was drawn with is the one sent too.
--}}
@use('App\Support\Admin\EventAccessWords')
@use('App\Support\Admin\Events\EventAccessFields as F')
@use('App\Support\Kit\NoPermission')
@php
    $group = F::GROUP;
    $set = F::ofAnswer($access);
    $refusedHere = $faults->form === $accessForm;
    $old = $refusedHere && is_array(old($group)) ? old($group) : null;
    $tickedAreas = $old !== null ? array_values(array_filter((array) ($old[F::AREAS] ?? []), 'is_string')) : $set['areaIds'];
    $setTools = [];
    $setToolUnlocks = [];
    foreach ($set['tools'] as $line) {
        $setTools[$line['toolId']] = $line['instructorFirst'];
        if ($line['unlockSeconds'] !== null) {
            $setToolUnlocks[$line['toolId']] = $line['unlockSeconds'];
        }
    }
    $oldTools = $old !== null && is_array($old[F::TOOLS] ?? null) ? $old[F::TOOLS] : null;
    $toolOn = static fn (string $id): bool => $oldTools !== null ? (($oldTools[$id]['on'] ?? null) === '1') : array_key_exists($id, $setTools);
    $toolWaits = static fn (string $id): bool => $oldTools !== null && ($oldTools[$id]['on'] ?? null) === '1' ? (($oldTools[$id]['instructorFirst'] ?? null) === '1') : ($setTools[$id] ?? true);
    $minutes = static fn (string $field, int $seconds): string => $old !== null && is_string($old[$field] ?? null) ? $old[$field] : (string) intdiv($seconds, F::MINUTE);
    $outside = $old !== null ? (($old[F::OUTSIDE] ?? null) === '1') : $set['instructorFirstAtOutsideDoors'];
    $setUnlocks = [];
    foreach ($set['unlockAreas'] as $setUnlock) {
        $setUnlocks[$setUnlock['areaId']] = $setUnlock['unlockSeconds'];
    }
    $oldUnlocks = $old !== null && is_array($old[F::UNLOCK] ?? null) ? $old[F::UNLOCK] : null;
    $unlockLimit = $accessChoices['unlockLimit'];
    $unlockHint = EventAccessWords::unlockHint($set['startsBeforeSeconds'], $unlockLimit);
    $unlockLine = static function (string $areaId) use ($setUnlocks, $oldUnlocks, $accessChoices): array {
        $seconds = $setUnlocks[$areaId] ?? $accessChoices['unlockStart'];
        $sent = $oldUnlocks !== null && is_array($oldUnlocks[$areaId] ?? null) ? $oldUnlocks[$areaId] : null;

        return [
            'on' => $oldUnlocks !== null ? ($sent !== null && ($sent['on'] ?? null) === '1') : array_key_exists($areaId, $setUnlocks),
            'hours' => $sent !== null && is_string($sent['hours'] ?? null) ? $sent['hours'] : (string) intdiv($seconds, F::HOUR),
            'minutes' => $sent !== null && is_string($sent['minutes'] ?? null) ? $sent['minutes'] : (string) intdiv($seconds % F::HOUR, F::MINUTE),
            'seconds' => $seconds,
        ];
    };
    $fields = $faults->refusalFor($accessForm)?->fields ?? [];
    $sentUnlocks = $old !== null ? F::unlockOrder($old) : [];
    $unlockFaults = [];
    $unlockListFault = null;
    foreach ($fields as $field => $words) {
        $field = (string) $field;
        if ($field !== $accessPrefix.'unlockAreas' && ! str_starts_with($field, $accessPrefix.'unlockAreas.')) {
            continue;
        }
        $index = explode('.', substr($field, strlen($accessPrefix.'unlockAreas.')))[0];
        if (ctype_digit($index) && isset($sentUnlocks[(int) $index])) {
            $unlockFaults[$sentUnlocks[(int) $index]] ??= $words;
        } else {
            $unlockListFault ??= $words;
        }
    }
    $sentToolOrder = [];
    foreach ($oldTools ?? [] as $sentToolId => $sentLine) {
        if (is_array($sentLine) && ($sentLine['on'] ?? null) === '1' && (string) $sentToolId !== '') {
            $sentToolOrder[] = (string) $sentToolId;
        }
    }
    $toolFaults = [];
    foreach ($fields as $field => $words) {
        if (preg_match('/^'.preg_quote($accessPrefix.'tools.', '/').'(\d+)\.unlockSeconds$/', (string) $field, $match) === 1 && isset($sentToolOrder[(int) $match[1]])) {
            $toolFaults[$sentToolOrder[(int) $match[1]]] ??= $words;
        }
    }
    $sentAreas = $old !== null ? array_values(array_filter((array) ($old[F::AREAS] ?? []), 'is_string')) : [];
    $sentTools = [];
    foreach ($oldTools ?? [] as $sentToolId => $sentLine) {
        if (is_array($sentLine) && ($sentLine['on'] ?? null) === '1') {
            $sentTools[] = (string) $sentToolId;
        }
    }
    $placeFaults = [F::AREAS => [], F::TOOLS => []];
    $listFaults = [F::AREAS => null, F::TOOLS => null];
    foreach ($fields as $field => $words) {
        foreach ([F::AREAS => $sentAreas, F::TOOLS => $sentTools] as $list => $sentIds) {
            $field = (string) $field;
            if ($field !== $accessPrefix.$list && ! str_starts_with($field, $accessPrefix.$list.'.')) {
                continue;
            }
            $index = explode('.', substr($field, strlen($accessPrefix.$list.'.')))[0];
            if (ctype_digit($index) && isset($sentIds[(int) $index])) {
                $placeFaults[$list][$sentIds[(int) $index]] = $words;
            } else {
                $listFaults[$list] ??= $words;
            }
        }
    }
    $areas = $accessChoices['areas'];
    $tools = $accessChoices['tools'];
    $id = static fn (string $name): string => $accessForm.'-access-'.$name;
@endphp
<fieldset class="mb-3" data-testid="eventAccessFields">
    <legend class="form-label">Access</legend>
    <p class="form-hint mt-0">{{ EventAccessWords::NOTHING_OPENS }}</p>
    <input type="hidden" name="{{ $group }}[{{ F::SENT }}]" value="1">
    @if ($accessDrawn)
        <input type="hidden" name="{{ $group }}[{{ F::DRAWN }}]" value="{{ $old !== null && is_string($old[F::DRAWN] ?? null) && \App\Support\Admin\RecordTags::keptFromSending(request(), $accessForm) ? $old[F::DRAWN] : F::signature($set) }}">
    @endif

    <fieldset class="mb-3" data-testid="eventAccessAreas" @disabled(! is_array($areas))>
        <legend class="form-label">Doors</legend>
        @if (is_array($areas))
            @if ($areas !== [])
                @php
                    $areaGroups = [];
                    foreach ($areas as $area) {
                        if ($area['depth'] === 0 || $areaGroups === []) {
                            $areaGroups[] = [];
                        }
                        $areaGroups[array_key_last($areaGroups)][] = $area;
                    }
                @endphp
                <div class="mh-options">
                    @foreach ($areaGroups as $areaGroup)
                        <div class="mh-options__item">
                            @foreach ($areaGroup as $area)
                                <label @class(['form-check', 'mh-inside-'.min($area['depth'], 3) => $area['depth'] > 0])>
                                    <input @class(['form-check-input', 'is-invalid' => isset($placeFaults[F::AREAS][$area['id']])]) type="checkbox" name="{{ $group }}[{{ F::AREAS }}][]" value="{{ $area['id'] }}" @checked(in_array($area['id'], $tickedAreas, true)) data-testid="eventAccessArea">
                                    <span class="form-check-label">{{ $area['name'] }}@if ($area['retired']) {{ EventAccessWords::RETIRED_MARK }}@endif</span>
                                </label>
                                @if (isset($placeFaults[F::AREAS][$area['id']]))
                                    <div class="invalid-feedback d-block" data-testid="eventAccessPlaceFault">{{ $placeFaults[F::AREAS][$area['id']] }}</div>
                                @endif
                                @include('admin.shared.eventAccessUnlock', ['unlockAreaId' => $area['id'], 'unlockDepth' => $area['depth'] + 1, 'unlockShownWhen' => $group.'['.F::AREAS.'][]:'.$area['id']])
                            @endforeach
                        </div>
                    @endforeach
                </div>
            @else
                <p class="text-secondary mb-1">No area is set up yet.</p>
            @endif
        @else
            @foreach ($access?->areas ?? [] as $area)
                <p class="mb-1" data-testid="eventAccessKeptArea">{{ $area->name }}</p>
                @if (array_key_exists($area->id, $setUnlocks))
                    @include('admin.shared.eventAccessUnlock', ['unlockAreaId' => $area->id, 'unlockDepth' => 1, 'unlockShownWhen' => null])
                @endif
            @endforeach
        @endif
        @if ($listFaults[F::AREAS] !== null)
            <div class="invalid-feedback d-block">{{ $listFaults[F::AREAS] }}</div>
        @endif
        @if ($unlockListFault !== null)
            <div class="invalid-feedback d-block" data-testid="eventAccessUnlockFault">{{ $unlockListFault }}</div>
        @endif
        @if (is_array($areas) && in_array(true, array_column($areas, 'retired'), true))
            <div class="form-hint" data-testid="eventAccessRetiredHint">{{ EventAccessWords::RETIRED_HINT }}</div>
        @endif
        <div class="form-hint">{{ is_array($areas) ? EventAccessWords::MOST : NoPermission::WORDS }}</div>
        @if ($areas instanceof \App\Support\Api\ShownRefusal)
            <x-refusal :refusal="$areas" />
        @endif
    </fieldset>
    @if (! is_array($areas))
        @foreach ($set['areaIds'] as $keptArea)
            <input type="hidden" name="{{ $group }}[{{ F::AREAS }}][]" value="{{ $keptArea }}">
        @endforeach
        @foreach ($set['unlockAreas'] as $keptUnlock)
            <input type="hidden" name="{{ $group }}[{{ F::UNLOCK }}][{{ $keptUnlock['areaId'] }}][on]" value="1">
            <input type="hidden" name="{{ $group }}[{{ F::UNLOCK }}][{{ $keptUnlock['areaId'] }}][hours]" value="{{ intdiv($keptUnlock['unlockSeconds'], F::HOUR) }}">
            <input type="hidden" name="{{ $group }}[{{ F::UNLOCK }}][{{ $keptUnlock['areaId'] }}][minutes]" value="{{ intdiv($keptUnlock['unlockSeconds'] % F::HOUR, F::MINUTE) }}">
            <input type="hidden" name="{{ $group }}[{{ F::UNLOCK }}][{{ $keptUnlock['areaId'] }}][{{ F::UNLOCK_DRAWN }}]" value="{{ $keptUnlock['unlockSeconds'] }}">
        @endforeach
    @endif

    <fieldset class="mb-3" data-testid="eventAccessTools" @disabled(! is_array($tools))>
        <legend class="form-label">Tools</legend>
        @if (is_array($tools))
            @if ($tools !== [])
                <div class="mh-options">
                    @foreach ($tools as $tool)
                        @php
                            $toolName = $group.'['.F::TOOLS.']['.$tool['id'].']';
                        @endphp
                        <div class="mb-1" data-testid="eventAccessTool">
                            <label class="form-check mb-0">
                                <input @class(['form-check-input', 'is-invalid' => isset($placeFaults[F::TOOLS][$tool['id']])]) type="checkbox" name="{{ $toolName }}[on]" value="1" @checked($toolOn($tool['id']))>
                                <span class="form-check-label">{{ $tool['name'] }}@if ($tool['retired']) {{ EventAccessWords::RETIRED_MARK }}@endif</span>
                            </label>
                            @if (isset($placeFaults[F::TOOLS][$tool['id']]))
                                <div class="invalid-feedback d-block" data-testid="eventAccessPlaceFault">{{ $placeFaults[F::TOOLS][$tool['id']] }}</div>
                            @endif
                            <label class="form-check mh-inside-1 mb-0" data-mh-shown-when="{{ $toolName }}[on]:1">
                                <input class="form-check-input" type="checkbox" name="{{ $toolName }}[instructorFirst]" value="1" @checked($toolWaits($tool['id'])) aria-describedby="{{ $id('waitsHint') }}" data-testid="eventAccessToolWaits">
                                <span class="form-check-label">Waits for an instructor</span>
                            </label>
                            @php
                                $oldToolUnlock = $oldTools !== null && is_array($oldTools[$tool['id']][F::UNLOCK] ?? null) ? $oldTools[$tool['id']][F::UNLOCK] : null;
                                $toolUnlockSeconds = $setToolUnlocks[$tool['id']] ?? $accessChoices['unlockStart'];
                                $toolUnlockOn = $oldTools !== null ? (($oldToolUnlock['on'] ?? null) === '1') : isset($setToolUnlocks[$tool['id']]);
                                $toolUnlockFault = $toolFaults[$tool['id']] ?? null;
                            @endphp
                            <div class="mh-inside-1 d-flex flex-wrap align-items-center gap-2" data-mh-shown-when="{{ $toolName }}[on]:1" data-testid="eventAccessToolUnlock">
                                <label class="form-check mb-0">
                                    <input class="form-check-input" type="checkbox" name="{{ $toolName }}[{{ F::UNLOCK }}][on]" value="1" @checked($toolUnlockOn) aria-describedby="{{ $id('toolUnlockHint') }}" data-testid="eventAccessToolUnlockOn">
                                    <span class="form-check-label">{{ EventAccessWords::KEEP_ON }}</span>
                                </label>
                                <span>{{ EventAccessWords::FOR }}</span>
                                <input type="number" min="0" step="1" inputmode="numeric" @class(['form-control', 'form-control-sm', 'w-auto', 'is-invalid' => $toolUnlockFault !== null])
                                       name="{{ $toolName }}[{{ F::UNLOCK }}][hours]" value="{{ is_array($oldToolUnlock) ? ($oldToolUnlock['hours'] ?? '') : intdiv($toolUnlockSeconds, F::HOUR) }}" aria-label="{{ EventAccessWords::HOURS }}" data-testid="eventAccessToolUnlockHours">
                                <span>{{ EventAccessWords::HOURS }}</span>
                                <input type="number" min="0" max="59" step="1" inputmode="numeric" @class(['form-control', 'form-control-sm', 'w-auto', 'is-invalid' => $toolUnlockFault !== null])
                                       name="{{ $toolName }}[{{ F::UNLOCK }}][minutes]" value="{{ is_array($oldToolUnlock) ? ($oldToolUnlock['minutes'] ?? '') : intdiv($toolUnlockSeconds % F::HOUR, F::MINUTE) }}" aria-label="{{ EventAccessWords::MINUTES }}" data-testid="eventAccessToolUnlockMinutes">
                                <span>{{ EventAccessWords::MINUTES }}</span>
                                <input type="hidden" name="{{ $toolName }}[{{ F::UNLOCK }}][{{ F::UNLOCK_DRAWN }}]" value="{{ $toolUnlockSeconds }}">
                            </div>
                            @if ($toolUnlockFault !== null)
                                <div class="invalid-feedback d-block mh-inside-1" data-testid="eventAccessToolUnlockFault">{{ $toolUnlockFault }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            @else
                <p class="text-secondary mb-1">No tool is set up yet.</p>
            @endif
        @else
            @foreach ($access?->tools ?? [] as $line)
                <p class="mb-1" data-testid="eventAccessKeptTool">{{ $line->tool->name }}</p>
            @endforeach
        @endif
        @if ($listFaults[F::TOOLS] !== null)
            <div class="invalid-feedback d-block">{{ $listFaults[F::TOOLS] }}</div>
        @endif
        @if (is_array($tools) && in_array(true, array_column($tools, 'retired'), true))
            <div class="form-hint" data-testid="eventAccessRetiredHint">{{ EventAccessWords::RETIRED_HINT }}</div>
        @endif
        <div class="form-hint">{{ is_array($tools) ? EventAccessWords::MOST : NoPermission::WORDS }}</div>
        @if (is_array($tools))
            <div class="form-hint" id="{{ $id('waitsHint') }}">{{ EventAccessWords::WAITS_HINT }}</div>
            <div class="form-hint" id="{{ $id('toolUnlockHint') }}">{{ EventAccessWords::TOOL_UNLOCK_HINT }}</div>
        @endif
        @if ($tools instanceof \App\Support\Api\ShownRefusal)
            <x-refusal :refusal="$tools" />
        @endif
    </fieldset>
    @if (! is_array($tools))
        @foreach ($set['tools'] as $keptTool)
            <input type="hidden" name="{{ $group }}[{{ F::TOOLS }}][{{ $keptTool['toolId'] }}][on]" value="1">
            @if ($keptTool['instructorFirst'])
                <input type="hidden" name="{{ $group }}[{{ F::TOOLS }}][{{ $keptTool['toolId'] }}][instructorFirst]" value="1">
            @endif
            @if ($keptTool['unlockSeconds'] !== null)
                <input type="hidden" name="{{ $group }}[{{ F::TOOLS }}][{{ $keptTool['toolId'] }}][{{ F::UNLOCK }}][on]" value="1">
                <input type="hidden" name="{{ $group }}[{{ F::TOOLS }}][{{ $keptTool['toolId'] }}][{{ F::UNLOCK }}][hours]" value="{{ intdiv($keptTool['unlockSeconds'], F::HOUR) }}">
                <input type="hidden" name="{{ $group }}[{{ F::TOOLS }}][{{ $keptTool['toolId'] }}][{{ F::UNLOCK }}][minutes]" value="{{ intdiv($keptTool['unlockSeconds'] % F::HOUR, F::MINUTE) }}">
                <input type="hidden" name="{{ $group }}[{{ F::TOOLS }}][{{ $keptTool['toolId'] }}][{{ F::UNLOCK }}][{{ F::UNLOCK_DRAWN }}]" value="{{ $keptTool['unlockSeconds'] }}">
            @endif
        @endforeach
    @endif

    <div class="row g-3">
        @foreach ([F::BEFORE => ['Minutes before', 'startsBeforeSeconds', $set['startsBeforeSeconds'], 'Before each meeting starts, from 0 to 120.'], F::AFTER => ['Minutes after', 'endsAfterSeconds', $set['endsAfterSeconds'], 'After each meeting ends, from 0 to 120.']] as $field => [$label, $sent, $seconds, $hint])
            <div class="col-12 col-sm-6">
                <x-field :field="$group.'.'.$field" :name="$group.'['.$field.']'" :id="$id($field)" :label="$label" type="number" min="0" :max="F::MOST_MINUTES" step="1" inputmode="numeric"
                         :value="$minutes($field, $seconds)" required :hint="$hint" :error="$faults->fieldFor($accessForm, $accessPrefix.$sent)" />
                <input type="hidden" name="{{ $group }}[{{ F::DRAWN_SECONDS }}][{{ $field }}]" value="{{ $seconds }}">
            </div>
        @endforeach
    </div>

    <div class="mt-3">
        <x-field :field="$group.'.'.F::OUTSIDE" :name="$group.'['.F::OUTSIDE.']'" :id="$id('outside')" label="Outside doors wait for an instructor" type="checkbox" :checked="$outside"
                 :hint="EventAccessWords::WAITS_HINT" testid="eventAccessOutside" />
    </div>
    @if (($accessNote ?? null) !== null)
        <p class="form-hint mb-0" data-testid="eventAccessNote">{{ $accessNote }}</p>
    @endif
</fieldset>
