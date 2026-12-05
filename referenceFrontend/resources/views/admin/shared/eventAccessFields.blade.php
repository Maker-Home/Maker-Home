{{--
    What a registration also unlocks (EVT-34), the one set of fields of an event's page
    (admin/events/show.blade.php) and of the course's Access overrides (admin/courses/fields.blade.php),
    all under the group App\Support\Admin\Events\EventAccessFields::GROUP, which reads them. $accessForm is
    the form's name on its page, as its refusal names it; $accessPrefix what comes before the group's
    fields in the operation's body ('access.' for an event and a course), so a refusal's field is drawn at
    its place; $access what is set now as the server answered it, or null for a new course;
    $accessChoices what App\Http\Controllers\Admin\Events\EventAccessChoices offers; $accessDrawn whether
    the form carries what it drew, so a change sends the group only where it differs; $accessNote, where
    given, a line the form says under the fields (the course's: classes already scheduled keep their
    access).

    One line of pills (<x-pills-field>), "During a class, also unlock an area or tool": the areas and the
    tools set, each pill saying which it is, "None" until one is added, and "+ Add", which searches the
    areas and the tools together by name (admin.picks.places). An area's pill sends it among the areas, a
    tool's among the tools; a tool added waits for an instructor to start with. A retired place still set
    has "(retired)" after its name, and the line says to remove it to save. The add control is drawn
    disabled with the kit's sentence for an admin who may not see the areas and the tools.

    Under the line, shown only while it holds a place (with script; with script off always), the window,
    "From, minutes before" and "Until, minutes after", side by side, in whole minutes from 0 to 120, with
    the hint that it is around each meeting, for everyone registered, each field carrying the seconds it
    was drawn from, so one left as drawn sends those seconds exactly; whether outside doors wait for an
    instructor; and, for each place set when the form was drawn, what it does beyond opening: a door kept
    unlocked by itself (EVT-39, admin/shared/eventAccessUnlock.blade.php), and a tool's "Waits for an
    instructor" and "Keep switched on", "for" hours and minutes, carried and refused as a door's unlock
    is. Each such line follows its pill: with script it is hidden, and sends nothing, once its pill is
    removed. After a refused save every field is drawn as it was sent, and a refusal that names a place is
    drawn under the line in the server's words, with the place's name; where the form goes on carrying the
    tag it was sent with (App\Support\Admin\RecordTags::keptFromSending()), what the group was drawn with
    is the one sent too.
--}}
@use('App\Support\Admin\EventAccessWords')
@use('App\Support\Admin\Events\EventAccessFields as F')
@use('App\Support\Kit\NoPermission')
@use('App\Support\Kit\Pills')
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
    $toolWaits = static fn (string $id): bool => $oldTools !== null && ($oldTools[$id]['on'] ?? null) === '1'
        ? (array_key_exists(F::LINE, $oldTools[$id]) ? ($oldTools[$id]['instructorFirst'] ?? null) === '1' : true)
        : ($setTools[$id] ?? true);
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
    $line = 'accessPlaces';
    $retiredOf = [];
    foreach ([...(is_array($areas) ? $areas : []), ...(is_array($tools) ? $tools : [])] as $listed) {
        $retiredOf[$listed['id']] = $listed['retired'];
    }
    $chosen = [];
    foreach ($access?->areas ?? [] as $area) {
        $chosen[] = ['id' => $area->id, 'name' => $area->name.(($retiredOf[$area->id] ?? false) ? ' '.EventAccessWords::RETIRED_MARK : ''), 'type' => EventAccessWords::AREA];
    }
    foreach ($access?->tools ?? [] as $toolLine) {
        $chosen[] = ['id' => $toolLine->tool->id, 'name' => $toolLine->tool->name.(($retiredOf[$toolLine->tool->id] ?? false) ? ' '.EventAccessWords::RETIRED_MARK : ''), 'type' => EventAccessWords::TOOL];
    }
    // The places as the form stands: as they were sent after a refused save, otherwise as they are set.
    $places = $chosen;
    if ($refusedHere && is_string(old(Pills::SHAPES.'.'.$line))) {
        $sentNames = old(Pills::NAMES.'.'.$line);
        $sentTypes = old(Pills::TYPES.'.'.$line);
        $places = [];
        foreach (is_array($sentNames) ? $sentNames : [] as $sentId => $sentWords) {
            $places[] = ['id' => (string) $sentId, 'name' => (string) $sentWords, 'type' => is_array($sentTypes) && is_string($sentTypes[$sentId] ?? null) ? $sentTypes[$sentId] : EventAccessWords::AREA];
        }
    }
    $nameOf = array_column($places, 'name', 'id');
    $lineWords = array_values(array_filter($listFaults));
    foreach ($placeFaults as $faultsOfList) {
        foreach ($faultsOfList as $placeId => $words) {
            $lineWords[] = ($nameOf[$placeId] ?? $placeId).': '.$words;
        }
    }
    $retiredShown = array_filter($places, static fn (array $place): bool => $retiredOf[$place['id']] ?? false) !== [];
    $shapes = [
        EventAccessWords::AREA => [[$group.'['.F::AREAS.'][]', Pills::ID]],
        EventAccessWords::TOOL => [[$group.'['.F::TOOLS.']['.Pills::ID.'][on]', '1']],
    ];
@endphp
<div data-testid="eventAccessFields">
    <input type="hidden" name="{{ $group }}[{{ F::SENT }}]" value="1">
    @if ($accessDrawn)
        <input type="hidden" name="{{ $group }}[{{ F::DRAWN }}]" value="{{ $old !== null && is_string($old[F::DRAWN] ?? null) && \App\Support\Admin\RecordTags::keptFromSending(request(), $accessForm) ? $old[F::DRAWN] : F::signature($set) }}">
    @endif
    <x-pills-field :form="$accessForm" :faults="$faults" :field="$accessPrefix.'places'" :name="$line" :label="EventAccessWords::LINE" :chosen="$chosen" :shapes="$shapes"
                   :search="route('admin.picks.places')" :add-label="EventAccessWords::ADD" :add-why-off="is_array($areas) && is_array($tools) ? null : NoPermission::WORDS"
                   :error="$lineWords === [] ? null : implode(' ', $lineWords)" :hint="$retiredShown ? EventAccessWords::RETIRED_HINT : null" testid="eventAccessPlaces" />
    <div data-mh-pills-shown="{{ $line }}" data-testid="eventAccessWindow">
        <x-field-row testid="eventAccessMinutes">
            @foreach ([F::BEFORE => ['From, minutes before', 'startsBeforeSeconds', $set['startsBeforeSeconds']], F::AFTER => ['Until, minutes after', 'endsAfterSeconds', $set['endsAfterSeconds']]] as $field => [$label, $sent, $seconds])
                <x-field :field="$group.'.'.$field" :name="$group.'['.$field.']'" :id="$id($field)" :label="$label" type="number" width="short" min="0" :max="F::MOST_MINUTES" step="1" inputmode="numeric"
                         :value="$minutes($field, $seconds)" required :aria-describedby="$id('windowHint')" :error="$faults->fieldFor($accessForm, $accessPrefix.$sent)" />
            @endforeach
        </x-field-row>
        @foreach ([F::BEFORE => $set['startsBeforeSeconds'], F::AFTER => $set['endsAfterSeconds']] as $field => $seconds)
            <input type="hidden" name="{{ $group }}[{{ F::DRAWN_SECONDS }}][{{ $field }}]" value="{{ $seconds }}">
        @endforeach
        <p class="form-hint mt-n2" id="{{ $id('windowHint') }}" data-testid="eventAccessWindowHint">{{ EventAccessWords::WINDOW_HINT }}</p>
        <div class="mb-3">
            <x-field :field="$group.'.'.F::OUTSIDE" :name="$group.'['.F::OUTSIDE.']'" :id="$id('outside')" label="Outside doors wait for an instructor" type="checkbox" :checked="$outside"
                     :hint="EventAccessWords::WAITS_HINT" testid="eventAccessOutside" />
        </div>
        @if ($places !== [])
            <fieldset class="mb-3" data-testid="eventAccessEachPlace">
                <legend class="form-label">{{ EventAccessWords::EACH_PLACE }}</legend>
                @foreach ($places as $place)
                    @if ($place['type'] === EventAccessWords::TOOL)
                        @php
                            $toolName = $group.'['.F::TOOLS.']['.$place['id'].']';
                            $oldToolUnlock = $oldTools !== null && is_array($oldTools[$place['id']][F::UNLOCK] ?? null) ? $oldTools[$place['id']][F::UNLOCK] : null;
                            $toolUnlockSeconds = $setToolUnlocks[$place['id']] ?? $accessChoices['unlockStart'];
                            $toolUnlockOn = $oldTools !== null ? (($oldToolUnlock['on'] ?? null) === '1') : isset($setToolUnlocks[$place['id']]);
                            $toolUnlockFault = $toolFaults[$place['id']] ?? null;
                        @endphp
                        <div class="mb-2" data-mh-pill-of="{{ $line }}:{{ $place['id'] }}" data-testid="eventAccessTool">
                            <div class="fw-medium">{{ $place['name'] }}</div>
                            <input type="hidden" name="{{ $toolName }}[{{ F::LINE }}]" value="1">
                            <label class="form-check mh-inside-1 mb-0">
                                <input class="form-check-input" type="checkbox" name="{{ $toolName }}[instructorFirst]" value="1" @checked($toolWaits($place['id'])) aria-describedby="{{ $id('waitsHint') }}" data-testid="eventAccessToolWaits">
                                <span class="form-check-label">Waits for an instructor</span>
                            </label>
                            <div class="mh-inside-1 d-flex flex-wrap align-items-center gap-2" data-testid="eventAccessToolUnlock">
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
                    @else
                        <div data-mh-pill-of="{{ $line }}:{{ $place['id'] }}" data-testid="eventAccessArea">
                            <div class="fw-medium">{{ $place['name'] }}</div>
                            @include('admin.shared.eventAccessUnlock', ['unlockAreaId' => $place['id'], 'unlockDepth' => 1, 'unlockShownWhen' => null])
                        </div>
                    @endif
                @endforeach
                @if ($unlockListFault !== null)
                    <div class="invalid-feedback d-block" data-testid="eventAccessUnlockFault">{{ $unlockListFault }}</div>
                @endif
                <div class="form-hint" id="{{ $id('waitsHint') }}">{{ EventAccessWords::WAITS_HINT }}</div>
                <div class="form-hint" id="{{ $id('toolUnlockHint') }}">{{ EventAccessWords::TOOL_UNLOCK_HINT }}</div>
            </fieldset>
        @endif
    </div>
    @if (($accessNote ?? null) !== null)
        <p class="form-hint mb-0" data-testid="eventAccessNote">{{ $accessNote }}</p>
    @endif
</div>
