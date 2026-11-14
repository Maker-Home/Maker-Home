{{--
    The providers (App\Http\Controllers\Admin\Providers\ShowProviders): each with its capability, its
    state, whether it does not fit (the API's reason on hover; the provider's page says it whole) and its
    recent faults, filtered as listProviders takes it, a page at a time.
--}}
@php
    use App\ApiClient\ListedCapability;
    use App\ApiClient\ProviderState;
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Providers">
    <div class="page-header d-print-none">
        <h1 class="page-title">Providers</h1>
        <p class="text-secondary mb-0">Each provider whose directory is in place, as its manifest describes it.</p>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <form method="get" action="{{ route('admin.providers') }}" class="row g-2 align-items-end" data-testid="providerFilters">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterCapability">Capability</label>
                    <select class="form-select" id="filterCapability" name="capability">
                        <option value="">Every capability</option>
                        @foreach (ListedCapability::cases() as $case)
                            <option value="{{ $case->value }}" @selected($capability === $case)>{{ IntegrationWords::capability($case) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterState">State</label>
                    <select class="form-select" id="filterState" name="state">
                        <option value="">Every state</option>
                        @foreach (ProviderState::cases() as $case)
                            <option value="{{ $case->value }}" @selected($state === $case)>{{ IntegrationWords::providerState($case) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-primary w-100">Show</button>
                </div>
            </form>
        </div>
    </div>

    <section class="card" aria-labelledby="providersTitle">
        <div class="card-header"><h2 class="card-title" id="providersTitle">Installed providers</h2></div>
        @if ($providers === [])
            <div class="card-body"><p class="mb-0" data-testid="noProviders">No provider is installed that fits.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The providers, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter" data-testid="providers">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Capability</th>
                            <th scope="col">State</th>
                            <th scope="col">Interface version</th>
                            <th scope="col">Recent faults</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($providers as $provider)
                            <tr data-testid="provider">
                                <td><a href="{{ route('admin.providers.show', ['providerId' => $provider->id]) }}">{{ $provider->name }}</a></td>
                                <td>{{ IntegrationWords::capability($provider->capability) }}</td>
                                <td><span class="badge {{ IntegrationWords::providerStateBadge($provider->state) }}">{{ IntegrationWords::providerState($provider->state) }}</span>@if (! $provider->fits) <span class="badge bg-danger-lt" data-testid="providerUnfit" title="{{ $provider->unfitReason }}">Does not fit</span>@endif</td>
                                <td>{{ $provider->interfaceVersion }}</td>
                                <td>
                                    @if ($provider->recentFaultCount > 0)
                                        <span class="badge bg-danger-lt">{{ $provider->recentFaultCount }}</span>
                                    @else
                                        0
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="card-footer">
            <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the providers" />
        </div>
    </section>
</x-layouts.admin>
