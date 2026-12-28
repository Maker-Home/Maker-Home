{{--
    The recent problems of a plugin, a section of its page after the form, drawn where the API answers its
    settings, a part of the page (#faultsList) that a test redraws: each problem with when, the Error cell with
    its type and its summary under it, what it was doing in words, Technical detail with the throw behind it
    behind Show, and its request id as a link to the System log for that request, a page at a time; its refusal
    where the list cannot be read.
--}}
@php
    use App\Support\Admin\IntegrationWords;
@endphp
<x-record-section id="faultsList" title="Recent problems" card flush testid="sectionFaults" data-mh-part>
    @if ($faultsRefusal !== null)
        <div class="card-body"><x-refusal :refusal="$faultsRefusal" /></div>
    @elseif ($faults === [])
        <div class="card-body"><x-empty testid="noFaults">No problems recorded.</x-empty></div>
    @else
        <x-table label="The problems" :headings="['When', 'Error', 'What it was doing', 'Technical detail', 'Request ID']" data-testid="faults">
            @foreach ($faults as $fault)
                <tr>
                    <td><x-moment :at="$fault->at" /></td>
                    <td>{{ IntegrationWords::faultType($fault->type) }}<div class="small text-secondary text-break">{{ $fault->summary }}</div></td>
                    <td>{{ IntegrationWords::action($fault->action) }}</td>
                    <td>
                        @if ($fault->detail !== null)
                            <details><summary>Show</summary><pre class="mb-0 mt-1 small">{{ $fault->detail }}</pre></details>
                        @else
                            <span class="text-secondary">None</span>
                        @endif
                    </td>
                    <td data-minor>
                        @if ($fault->requestId !== null)
                            <x-button variant="link" small :href="route('admin.log', ['requestId' => $fault->requestId])" operation="listLogEntries" testid="faultRequest"><code>{{ $fault->requestId }}</code></x-button>
                        @else
                            <span class="text-secondary">None</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-table>
        <x-pager :list="$faultsPage" target="faultsList runsList" :first="$firstFaults" :previous="$previousFaults" :next="$nextFaults" label="Pages of the problems" footer />
    @endif
</x-record-section>
