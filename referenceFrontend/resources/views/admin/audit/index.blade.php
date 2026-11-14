{{--
    The audit trail (App\Http\Controllers\Admin\Audit\ListAuditEntries): a search by time, by who, by
    record, by a setting's key, by the person it is about, by kind, by operation and by request, and the entries found, each with who did it, through
    what, from where, and each field's change as its audit class allows.
--}}
@php
    $text = static fn (mixed $value): string => is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $named = static fn (mixed $value): string => is_string($value) ? $value : ($value instanceof BackedEnum ? (string) $value->value : '');
@endphp
<x-layouts.admin title="Audit trail">
    <div class="page-header d-print-none">
        <h1 class="page-title">Audit trail</h1>
        <p class="text-secondary mb-0">Everything that changed a record, every sensitive reading, every sign-in and every security event. Entries are only ever added.</p>
    </div>
    <section class="card mb-3" aria-labelledby="auditFilterTitle">
        <div class="card-header"><h2 class="card-title" id="auditFilterTitle">Search</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.audit') }}" class="row g-2 align-items-end" data-testid="auditSearch">
                @foreach ([
                    'from' => ['From, in '.$zone->getName(), 'datetime-local'],
                    'to' => ['Before, in '.$zone->getName(), 'datetime-local'],
                    'actorPersonId' => ['Done by the person', 'text'],
                    'integrationKeyId' => ['Done with the integration key', 'text'],
                    'recordKind' => ['Kind of record', 'text'],
                    'recordId' => ['Record id', 'text'],
                    'settingKey' => ['Setting key', 'text'],
                    'operationId' => ['Operation', 'text'],
                    'requestId' => ['Request id', 'text'],
                    'aboutPersonId' => ['About the person', 'text'],
                ] as $filterName => [$filterLabel, $filterType])
                    <div class="col-12 col-md-6 col-xl-3">
                        <label class="form-label" for="audit-{{ $filterName }}">{{ $filterLabel }}</label>
                        <input type="{{ $filterType }}" @class(['form-control', 'is-invalid' => $listRefusal?->concerns($filterName)]) id="audit-{{ $filterName }}" name="{{ $filterName }}" value="{{ $filters[$filterName] ?? '' }}" spellcheck="false"
                               @if ($listRefusal?->concerns($filterName)) aria-describedby="audit-{{ $filterName }}-error" aria-invalid="true" @endif>
                        @if ($listRefusal?->concerns($filterName))
                            <div class="invalid-feedback" id="audit-{{ $filterName }}-error">{{ $listRefusal->fields[$filterName] }}</div>
                        @endif
                    </div>
                @endforeach
                <div class="col-12 col-md-6 col-xl-3">
                    <label class="form-label" for="audit-kind">Kind of entry</label>
                    <select class="form-select" id="audit-kind" name="kind">
                        <option value="">Any</option>
                        @foreach ($kinds as $kind)
                            <option value="{{ $kind->value }}" @selected(($filters['kind'] ?? '') === $kind->value)>{{ $kind->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-6 col-xl-3">
                    <button type="submit" class="btn btn-primary w-100">Search</button>
                </div>
            </form>
        </div>
    </section>
    <section class="card" aria-labelledby="entriesTitle" data-testid="auditEntries">
        <div class="card-header"><h2 class="card-title" id="entriesTitle">Entries</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($entries === [])
            <div class="card-body"><p class="mb-0 text-secondary">No entry on this page.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The entries, which scroll sideways on a narrow screen">
                <table class="table card-table">
                    <thead>
                        <tr>
                            <th scope="col">When</th>
                            <th scope="col">Kind</th>
                            <th scope="col">Who</th>
                            <th scope="col">Record</th>
                            <th scope="col">Changes</th>
                            <th scope="col">From</th>
                            <th scope="col">Request</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $entry)
                            <tr data-testid="auditEntry" data-id="{{ $entry->id }}">
                                <td><x-moment :at="$entry->at" /></td>
                                <td><span class="badge bg-secondary-lt">{{ $named($entry->kind) }}</span></td>
                                <td>
                                    <div>{{ $named($entry->actor->kind) }}
                                        @if ($entry->actor->personId !== null)
                                            <a href="{{ route('admin.audit', ['actorPersonId' => $entry->actor->personId]) }}"><code>{{ $entry->actor->personId }}</code></a>
                                        @endif
                                        @if ($entry->actor->integrationKeyId !== null)
                                            <a href="{{ route('admin.audit', ['integrationKeyId' => $entry->actor->integrationKeyId]) }}"><code>{{ $entry->actor->integrationKeyId }}</code></a>
                                        @endif
                                    </div>
                                    @if ($entry->actor->forPersonId !== null)
                                        <div class="small">for <code>{{ $entry->actor->forPersonId }}</code></div>
                                    @endif
                                    @if ($entry->actor->cause !== null)
                                        <div class="small">because {{ $entry->actor->cause }}</div>
                                    @endif
                                    <div class="small text-secondary">with {{ $named($entry->credential->kind) }}{{ $entry->credential->scope !== null ? ', scope '.$named($entry->credential->scope) : '' }}{{ $entry->operationId !== null ? ', through '.$entry->operationId : '' }}</div>
                                </td>
                                <td>
                                    {{ $entry->record->kind }}
                                    <div><a href="{{ route('admin.audit', ['recordKind' => $entry->record->kind, 'recordId' => $entry->record->id]) }}"><code>{{ $entry->record->id }}</code></a></div>
                                </td>
                                <td>
                                    @if ($entry->changes === [])
                                        <span class="text-secondary">—</span>
                                    @else
                                        <ul class="list-unstyled mb-0">
                                            @foreach ($entry->changes as $change)
                                                <li data-testid="auditChange">
                                                    <code>{{ $change->field }}</code>
                                                    @if ($named($change->auditClass) === 'secret')
                                                        changed (a secret: its value is never kept)
                                                    @elseif ($named($change->auditClass) === 'sensitive' && $change->before === null && $change->after === null)
                                                        changed (its values were removed, or are not shown to you)
                                                    @else
                                                        {{ $change->before === null ? '—' : $text($change->before) }} → {{ $change->after === null ? '—' : $text($change->after) }}
                                                        @if ($named($change->auditClass) === 'sensitive')
                                                            <span class="text-secondary small">(sensitive)</span>
                                                        @endif
                                                    @endif
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </td>
                                <td class="small">
                                    <div>Stated: {{ $entry->from->statedAddress ?? '—' }}</div>
                                    <div>Connection: {{ $entry->from->connectionAddress ?? '—' }}</div>
                                    <div>Vouched by: {{ $named($entry->from->vouchedBy) }}</div>
                                </td>
                                <td>
                                    @if ($entry->requestId !== null)
                                        <a href="{{ route('admin.audit', ['requestId' => $entry->requestId]) }}"><code>{{ $entry->requestId }}</code></a>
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
