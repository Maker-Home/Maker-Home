{{--
    The Services page (App\Http\Controllers\Admin\Services\ListServices, SVC-1, SVC-3, SVC-7): $services is a
    page of the API's list and $cursor the page's cursor. Each row names the service, its prices with how often
    each is charged, who may take it, its grace, how many units are free for one that hands out numbered units,
    and whether it may be taken now (ServiceWords). $mayManage draws Add a service and, on each row, Change,
    each opening its form in a modal; $seesUnits draws Units for a service with numbered units; $listsHoldings
    draws Who holds what. On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ServiceWords')
<x-layouts.admin title="Services">
    <x-page-header title="Services">
        What members pay for beside their membership, such as storage. Each is charged on the member's billing day, with their membership.
        @if ($mayManage || $listsHoldings)
            <x-slot:actions>
                @if ($listsHoldings)
                    <a class="btn btn-outline-primary" href="{{ route('admin.services.holdings') }}" data-testid="whoHoldsWhat">Who holds what</a>
                @endif
                @if ($mayManage)
                    <a class="btn btn-primary" href="{{ route('admin.services.new') }}" data-mh-modal data-testid="addService">Add a service</a>
                @endif
            </x-slot:actions>
        @endif
    </x-page-header>
    @include('admin.shared.done')
    <x-card title="Services" id="servicesTitle" flush testid="services">
        @if ($services->items === [])
            <x-empty testid="noServices">No service yet. Members have nothing to take beside their membership.</x-empty>
        @else
            <x-table label="Services" :headings="[...['Name', 'Price', 'Who takes it', 'Grace period', 'Units', 'Offered'], ...($mayManage || $seesUnits ? ['Actions'] : [])]" :actions="$mayManage || $seesUnits">
                @foreach ($services->items as $service)
                    <tr data-testid="serviceRow">
                        <td>{{ $service->name }}</td>
                        <td>{{ ServiceWords::prices($service->terms) }}</td>
                        <td>{{ ServiceWords::takenBy($service->takenBy) }}</td>
                        <td>{{ MembershipWords::grace($service->gracePeriodSeconds) }}</td>
                        <td data-testid="serviceFree">{{ ServiceWords::freeUnits($service) ?? 'Not numbered' }}</td>
                        <td data-testid="serviceOffered">{{ $service->offered ? 'Yes' : 'No' }}</td>
                        @if ($mayManage || $seesUnits)
                            <td>
                                <div class="btn-list">
                                    @if ($mayManage)
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.services.edit', ['serviceId' => $service->id]) }}" data-mh-modal data-testid="changeService">Edit<span class="visually-hidden"> {{ $service->name }}</span></a>
                                    @endif
                                    @if ($seesUnits && $service->numbered)
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.services.units', ['serviceId' => $service->id]) }}" data-testid="serviceUnits">Units<span class="visually-hidden"> of {{ $service->name }}</span></a>
                                    @endif
                                </div>
                            </td>
                        @endif
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager footer :first="$cursor !== null ? route('admin.services.index') : null" :next="$services->nextCursor !== null ? route('admin.services.index', ['cursor' => $services->nextCursor]) : null" label="Pages of the services" />
    </x-card>
</x-layouts.admin>
