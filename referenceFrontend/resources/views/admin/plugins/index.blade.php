{{--
    The plugins (App\Http\Controllers\Admin\Plugins\ShowPlugins): each with its capability, its
    state, whether it does not fit (the API's reason on hover; the plugin's page says it whole) and its
    recent faults, filtered as listPlugins takes it, a page at a time.
--}}
@php
    use App\ApiClient\Capability;
    use App\ApiClient\PluginState;
    use App\Support\Admin\IntegrationWords;
@endphp
<x-layouts.admin title="Plugins">
    <div class="page-header d-print-none">
        <h1 class="page-title">Plugins</h1>
        <p class="text-secondary mb-0">Each plugin whose directory is in place, as its manifest describes it.</p>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <form method="get" action="{{ route('admin.plugins') }}" class="row g-2 align-items-end" data-testid="pluginFilters">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterCapability">Capability</label>
                    <select class="form-select" id="filterCapability" name="capability">
                        <option value="">Every capability</option>
                        @foreach (Capability::cases() as $case)
                            <option value="{{ $case->value }}" @selected($capability === $case)>{{ IntegrationWords::capability($case) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterState">State</label>
                    <select class="form-select" id="filterState" name="state">
                        <option value="">Every state</option>
                        @foreach (PluginState::cases() as $case)
                            <option value="{{ $case->value }}" @selected($state === $case)>{{ IntegrationWords::pluginState($case) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-primary w-100">Show</button>
                </div>
            </form>
        </div>
    </div>

    <section class="card" aria-labelledby="pluginsTitle">
        <div class="card-header"><h2 class="card-title" id="pluginsTitle">Installed plugins</h2></div>
        @if ($plugins === [])
            <div class="card-body"><p class="mb-0" data-testid="noPlugins">No plugin is installed that fits.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The plugins, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter" data-testid="plugins">
                    <thead>
                        <tr>
                            <th scope="col">Name</th>
                            <th scope="col">Capability</th>
                            <th scope="col">State</th>
                            <th scope="col">Built for version</th>
                            <th scope="col">Recent faults</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($plugins as $plugin)
                            <tr data-testid="plugin">
                                <td><a href="{{ route('admin.plugins.show', ['pluginId' => $plugin->id]) }}">{{ $plugin->name }}</a></td>
                                <td>{{ IntegrationWords::capability($plugin->capability) }}</td>
                                <td><span class="badge {{ IntegrationWords::pluginStateBadge($plugin->state) }}">{{ IntegrationWords::pluginState($plugin->state) }}</span>@if (! $plugin->fits) <span class="badge bg-danger-lt" data-testid="pluginUnfit" title="{{ $plugin->unfitReason }}">Does not fit</span>@endif</td>
                                <td>{{ $plugin->interfaceVersion }}</td>
                                <td>
                                    @if ($plugin->recentFaultCount > 0)
                                        <span class="badge bg-danger-lt">{{ $plugin->recentFaultCount }}</span>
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
            <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the plugins" />
        </div>
    </section>
</x-layouts.admin>
