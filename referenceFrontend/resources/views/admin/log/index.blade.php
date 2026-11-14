{{--
    The stored log (App\Http\Controllers\Admin\Log\ListLogEntries): a search by time, by request, by
    person, by a line's id and by level, and the lines found, each with its named context and a link to
    the line alone. The log never holds a secret.
--}}
<x-layouts.admin title="Log">
    <div class="page-header d-print-none">
        <h1 class="page-title">Log</h1>
        <p class="text-secondary mb-0">What the system wrote down as it ran. Reading it asks you to have proven who you are in the last few minutes.</p>
    </div>
    <section class="card mb-3" aria-labelledby="logFilterTitle">
        <div class="card-header"><h2 class="card-title" id="logFilterTitle">Search</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.log') }}" class="row g-2 align-items-end" data-testid="logSearch">
                @foreach ([
                    'from' => ['From, in '.$zone->getName(), 'datetime-local'],
                    'to' => ['Before, in '.$zone->getName(), 'datetime-local'],
                    'requestId' => ['Request id', 'text'],
                    'personId' => ['About what this person did', 'text'],
                    'id' => ['One line, by its id', 'text'],
                ] as $filterName => [$filterLabel, $filterType])
                    <div class="col-12 col-md-6 col-xl-2">
                        <label class="form-label" for="log-{{ $filterName }}">{{ $filterLabel }}</label>
                        <input type="{{ $filterType }}" @class(['form-control', 'is-invalid' => $listRefusal?->concerns($filterName)]) id="log-{{ $filterName }}" name="{{ $filterName }}" value="{{ $filters[$filterName] ?? '' }}" spellcheck="false"
                               @if ($listRefusal?->concerns($filterName)) aria-describedby="log-{{ $filterName }}-error" aria-invalid="true" @endif>
                        @if ($listRefusal?->concerns($filterName))
                            <div class="invalid-feedback" id="log-{{ $filterName }}-error">{{ $listRefusal->fields[$filterName] }}</div>
                        @endif
                    </div>
                @endforeach
                <div class="col-12 col-md-6 col-xl-2">
                    <label class="form-label" for="log-level">At this level or above</label>
                    <select class="form-select" id="log-level" name="level">
                        <option value="">Any</option>
                        @foreach ($levels as $level)
                            <option value="{{ $level->value }}" @selected(($filters['level'] ?? '') === $level->value)>{{ $level->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-6 col-xl-2">
                    <button type="submit" class="btn btn-primary w-100">Search</button>
                </div>
            </form>
        </div>
    </section>
    <section class="card" aria-labelledby="linesTitle" data-testid="logEntries">
        <div class="card-header"><h2 class="card-title" id="linesTitle">Lines</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($entries === [])
            <div class="card-body"><p class="mb-0 text-secondary">No line on this page.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The lines, which scroll sideways on a narrow screen">
                <table class="table card-table">
                    <thead>
                        <tr>
                            <th scope="col">When</th>
                            <th scope="col">Level</th>
                            <th scope="col">Message</th>
                            <th scope="col">Context</th>
                            <th scope="col">Request</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            @php $entryLevel = is_string($entry->level) ? $entry->level : $entry->level->value; @endphp
                            <tr data-testid="logEntry">
                                <td><a href="{{ route('admin.log', ['id' => $entry->id]) }}"><x-moment :at="$entry->at" /><span class="visually-hidden">, this line alone</span></a></td>
                                <td><span @class(['badge', 'bg-danger-lt' => $entryLevel === 'error', 'bg-warning-lt' => $entryLevel === 'warning', 'bg-info-lt' => $entryLevel === 'info', 'bg-secondary-lt' => $entryLevel === 'debug'])>{{ $entryLevel }}</span></td>
                                <td>{{ $entry->message }}</td>
                                <td>
                                    @if ($entry->context === [])
                                        <span class="text-secondary">—</span>
                                    @else
                                        <pre class="mb-0 small">{{ json_encode($entry->context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                                    @endif
                                </td>
                                <td>
                                    @if ($entry->requestId !== null)
                                        <a href="{{ route('admin.log', ['requestId' => $entry->requestId]) }}"><code>{{ $entry->requestId }}</code></a>
                                        <div class="small"><a href="{{ route('admin.audit', ['requestId' => $entry->requestId]) }}">Its audit entries</a></div>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="card-footer">
            <x-admin.pager :next="$next" :first="$first" />
        </div>
    </section>
</x-layouts.admin>
