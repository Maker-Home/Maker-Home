{{--
    The stored log (App\Http\Controllers\Admin\Log\ListLogEntries): a search by time, by request, by
    person, by a line's id and by level, and the lines found, each with its named context and a link to
    the line alone. The log never holds a secret.

    The lines are a table that stacks on a phone. A line's context is folded under it, a <details>
    element that opens on a press with script off and holds the same text as before. The level is asked
    as plain choices. A line's id is set by the link on its time, so its field is drawn only while it is
    set, to be seen and cleared.
--}}
@php
    use App\Support\Admin\Words;

    $typed = [
        'from' => ['From', 'datetime-local'],
        'to' => ['Until', 'datetime-local'],
        'requestId' => ['Request id', 'text'],
        'personId' => ['What this person did', 'text'],
        'id' => ['One line, by its id', 'text'],
    ];
    // Set by a link on a line, and drawn only while set.
    $setByLinks = ['id'];
    $levelChoices = ['' => 'Any'];
    foreach ($levels as $level) {
        $levelChoices[$level->value] = Words::of($level);
    }
    $active = count(array_filter($filters, static fn (?string $value): bool => $value !== null && $value !== ''));
@endphp
<x-layouts.admin title="System log">
    <x-page-header title="System log">What the server noted as it ran: errors, warnings and details for whoever looks after it. You may be asked to confirm it is you.</x-page-header>

    <x-filters :action="route('admin.log')" id="logFilters" :active="$active" label="Search the log" data-testid="logSearch">
        @foreach ($typed as $filterName => [$filterLabel, $filterType])
            @continue(in_array($filterName, $setByLinks, true) && ($filters[$filterName] ?? '') === '')
            <div>
                <label class="form-label" for="log-{{ $filterName }}">{{ $filterLabel }}</label>
                <input type="{{ $filterType }}" @class(['form-control', 'is-invalid' => $listRefusal?->concerns($filterName)]) id="log-{{ $filterName }}" name="{{ $filterName }}" value="{{ $filters[$filterName] ?? '' }}" spellcheck="false"
                       @if ($listRefusal?->concerns($filterName)) aria-describedby="log-{{ $filterName }}-error" aria-invalid="true" @endif>
                @if ($listRefusal?->concerns($filterName))
                    <div class="invalid-feedback" id="log-{{ $filterName }}-error">{{ $listRefusal->fields[$filterName] }}</div>
                @endif
            </div>
        @endforeach
        <x-choices name="level" id="log-level" label="This level or worse" :choices="$levelChoices" :value="$filters['level'] ?? ''" />
        <p class="form-hint mb-0" data-testid="logTimes">Times are in the organization's own time zone.</p>
    </x-filters>

    <section class="card" aria-labelledby="linesTitle" data-testid="logEntries">
        <div class="card-header"><h2 class="card-title" id="linesTitle">Lines</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($entries === [])
            <x-empty testid="noLines">
                No lines found.
                @if ($active > 0)
                    <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.log') }}">Show every line</a></x-slot:action>
                @endif
            </x-empty>
        @else
            <x-table label="Log lines" :headings="['When', 'Level', 'Message', 'Details', 'Request']">
                @foreach ($entries as $entry)
                    @php $entryLevel = is_string($entry->level) ? $entry->level : $entry->level->value; @endphp
                    <tr data-testid="logEntry">
                        <td><a href="{{ route('admin.log', ['id' => $entry->id]) }}"><x-moment :at="$entry->at" /><span class="visually-hidden">, this line alone</span></a></td>
                        <td><span @class(['badge', 'bg-danger-lt' => $entryLevel === 'error', 'bg-warning-lt' => $entryLevel === 'warning', 'bg-info-lt' => $entryLevel === 'info', 'bg-secondary-lt' => $entryLevel === 'debug'])>{{ Words::of($entry->level) }}</span></td>
                        <td>{{ $entry->message }}</td>
                        <td>
                            @if ($entry->context === [])
                                <span class="text-secondary">None</span>
                            @else
                                <details data-testid="logContext">
                                    <summary class="link-primary">{{ count($entry->context) === 1 ? '1 detail' : count($entry->context).' details' }}</summary>
                                    <pre class="mb-0 mt-1 small">{{ json_encode($entry->context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                                </details>
                            @endif
                        </td>
                        <td>
                            @if ($entry->requestId !== null)
                                <a href="{{ route('admin.log', ['requestId' => $entry->requestId]) }}"><code>{{ $entry->requestId }}</code></a>
                                <div class="small"><a href="{{ route('admin.audit', ['requestId' => $entry->requestId]) }}">In the audit trail</a></div>
                            @else
                                <span class="text-secondary">None</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <div class="card-footer">
            <x-admin.pager :next="$next" :first="$first" />
        </div>
    </section>
</x-layouts.admin>
