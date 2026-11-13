{{--
    One import run (App\Http\Controllers\Admin\Imports\ShowImportRun): its facts, its comparison with the
    source, and the records it could not place, a page at a time.
--}}
@php
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Import run">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.imports') }}">Imports</a></div>
                <h1 class="page-title">{{ $run->dryRun ? 'A dry run' : 'A real run' }}{{ $run->personId !== null ? ' for one person' : '' }}</h1>
            </div>
            <div class="col-auto">
                @if ($run->dryRun)
                    <span class="badge bg-info-lt me-1" data-testid="dryRun">Writes nothing</span>
                @endif
                <span class="badge {{ IntegrationWords::stateBadge($run->state) }}" data-testid="runState">{{ IntegrationWords::importState($run->state) }}</span>
            </div>
        </div>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div class="row row-cards">
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="factsTitle">
                <div class="card-header"><h2 class="card-title" id="factsTitle">The run</h2></div>
                <div class="card-body">
                    <dl class="row mb-0" data-testid="runFacts">
                        <dt class="col-sm-6">Import source</dt>
                        <dd class="col-sm-6"><a href="{{ route('admin.providers.show', ['providerId' => $run->providerId]) }}"><code>{{ $run->providerId }}</code></a></dd>
                        @if ($run->personId !== null)
                            <dt class="col-sm-6">Person</dt>
                            <dd class="col-sm-6"><code>{{ $run->personId }}</code></dd>
                        @endif
                        <dt class="col-sm-6">Started by</dt>
                        <dd class="col-sm-6">@if ($run->startedByPersonId === null) The schedule @else <code>{{ $run->startedByPersonId }}</code> @endif</dd>
                        <dt class="col-sm-6">Started</dt>
                        <dd class="col-sm-6"><x-admin.moment :at="$run->startedAt" /></dd>
                        <dt class="col-sm-6">Finished</dt>
                        <dd class="col-sm-6"><x-admin.moment :at="$run->finishedAt" /></dd>
                        <dt class="col-sm-6">Records not placed</dt>
                        <dd class="col-sm-6">{{ $run->unplacedCount }}</dd>
                        <dt class="col-sm-6">People who look like someone on record</dt>
                        <dd class="col-sm-6">{{ $run->possibleDuplicateCount }}</dd>
                    </dl>
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="comparisonTitle">
                <div class="card-header"><h2 class="card-title" id="comparisonTitle">Compared with the source</h2></div>
                @if ($run->comparison === [])
                    <div class="card-body"><p class="mb-0" data-testid="noComparison">The comparison comes when the run finishes.</p></div>
                @else
                    <div class="table-responsive" tabindex="0" role="region" aria-label="The comparison, which scrolls sideways on a narrow screen">
                        <table class="table card-table table-vcenter" data-testid="comparison">
                            <thead>
                                <tr>
                                    <th scope="col">What is counted</th>
                                    <th scope="col">At the source</th>
                                    <th scope="col">Here</th>
                                    <th scope="col">Difference</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($run->comparison as $row)
                                    <tr>
                                        <td>{{ $row->measure }}</td>
                                        <td>{{ $row->source }}</td>
                                        <td>{{ $row->here }}</td>
                                        <td>
                                            @if ($row->here === $row->source)
                                                <span class="badge bg-success-lt">None</span>
                                            @else
                                                <span class="badge bg-warning-lt">{{ $row->here - $row->source }}</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer text-secondary">Money is counted in minor units.</div>
                @endif
            </section>
        </div>
        <div class="col-12">
            <section class="card" aria-labelledby="unplacedTitle">
                <div class="card-header"><h2 class="card-title" id="unplacedTitle">Records it could not place</h2></div>
                @if ($unplacedRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$unplacedRefusal" /></div>
                @elseif ($unplaced === [])
                    <div class="card-body"><p class="mb-0" data-testid="noUnplaced">Every record was placed.</p></div>
                @else
                    <div class="table-responsive" tabindex="0" role="region" aria-label="The records not placed, which scroll sideways on a narrow screen">
                        <table class="table card-table table-vcenter" data-testid="unplaced">
                            <thead>
                                <tr>
                                    <th scope="col">Kind</th>
                                    <th scope="col">Source's reference</th>
                                    <th scope="col">Why</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($unplaced as $record)
                                    <tr>
                                        <td>{{ $record->kind }}</td>
                                        <td><code>{{ $record->sourceReference }}</code></td>
                                        <td>{{ $record->reason }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="card-footer">
                        <x-admin.pager :first="$firstUnplaced" :next="$nextUnplaced" label="Pages of the records not placed" />
                    </div>
                @endif
            </section>
        </div>
    </div>
</x-layouts.admin>
