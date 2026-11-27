{{--
    The stored log (App\Http\Controllers\Admin\Log\ListLogEntries, ADM-1): $entries is a page of
    listLogEntries and $cursor the page's cursor. Over it stands the list's bar (<x-list-bar>, $bar), drawn
    from what the list declares (App\Http\Controllers\Admin\Log\LogList): one form with When, Level,
    Request id and Done by, and under Add filter one line by its id, sent by its one Apply; then Clear all.
    $entries is null where the API refused, with $listRefusal then, shown above the lines. $kept is the
    address's filters, for the pager. The log never holds a secret.

    The lines are a table that stacks on a phone. A line's context is folded under it, a <details>
    element that opens on a press with script off. A line's time links to the line alone and its request to
    the lines of that request, each the list with that filter set, which the bar draws as a pill; "In the
    audit trail" leads to what the same request changed.
--}}
@php
    use App\Support\Admin\Words;

    $items = $entries !== null ? $entries->items : [];
@endphp
<x-layouts.admin title="System log">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="System log">What the server noted as it ran, to find out what went wrong: errors, warnings and details for whoever looks after it. Who changed what is in the Audit trail. Lines are removed after a set time. You may be asked to confirm it is you.</x-page-header>

    <x-list-bar :bar="$bar" label="System log" class="mb-3" />

    <x-list-bar.results>
        <section class="card" aria-labelledby="linesTitle" data-testid="logEntries">
            <div class="card-header"><h2 class="card-title" id="linesTitle">Lines</h2></div>
            @if ($listRefusal !== null)
                <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
            @elseif ($items === [])
                <x-empty testid="noLines">No lines found.</x-empty>
            @else
                <x-table label="Log lines" :headings="['When', 'Level', 'Message', 'Details', 'Request']">
                    @foreach ($items as $entry)
                        @php $entryLevel = is_string($entry->level) ? $entry->level : $entry->level->value; @endphp
                        <tr data-testid="logEntry">
                            <td><a href="{{ route('admin.log', ['id' => $entry->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}"><x-moment :at="$entry->at" /><span class="visually-hidden">, this line alone</span></a></td>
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
                                    <a href="{{ route('admin.log', ['requestId' => $entry->requestId]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}"><code>{{ $entry->requestId }}</code></a>
                                    <div class="small"><a href="{{ route('admin.audit', ['requestId' => $entry->requestId]) }}">In the audit trail</a></div>
                                @else
                                    <span class="text-secondary">None</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$entries" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.log', $kept) : null"
                           :previous="$entries !== null && $entries->previousCursor !== null ? route('admin.log', [...$kept, 'cursor' => $entries->previousCursor]) : null"
                           :next="$entries !== null && $entries->nextCursor !== null ? route('admin.log', [...$kept, 'cursor' => $entries->nextCursor]) : null" label="Pages of the system log" />
        </section>
    </x-list-bar.results>
</x-layouts.admin>
