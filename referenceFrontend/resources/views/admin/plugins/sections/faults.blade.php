{{--
    The recent problems of a plugin, a section of its page after the form (App\Http\Controllers\Admin\Plugins\ShowPlugin),
    drawn where the API answers its settings, a part of the page (#faultsList) that a test redraws: each
    problem with when, its type and what it was doing in words, its technical detail behind Show and its
    request id, a page at a time; its refusal where the list cannot be read.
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
                    <td>{{ IntegrationWords::faultType($fault->type) }}</td>
                    <td>{{ IntegrationWords::action($fault->action) }}</td>
                    <td><details><summary>Show</summary><span class="text-break">{{ $fault->summary }}</span></details></td>
                    <td data-minor><code>{{ $fault->requestId ?? 'None' }}</code></td>
                </tr>
            @endforeach
        </x-table>
        <x-admin.pager :list="$faultsPage" target="faultsList runsList" :first="$firstFaults" :previous="$previousFaults" :next="$nextFaults" label="Pages of the problems" footer />
    @endif
</x-record-section>
