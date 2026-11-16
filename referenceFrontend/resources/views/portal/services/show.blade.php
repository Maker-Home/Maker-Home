{{--
    The member's Services page (App\Http\Controllers\Portal\Services\ShowServices): $holdings are the services
    they hold, each with its unit and where it is, how often it is charged, its last paid day and what comes
    next, and End it, an "are you sure", for one that still runs; $services are the services members take
    themselves, each with its prices, how many units are free for one with numbered units, and a Take link for
    each price, or the server's words where no unit is free. A list the API refused says so in its place
    ($holdingsRefused, $servicesRefused). The sentence that says what was done, or a refusal, is at the top.
    Works with script switched off; on a phone each list is a stack of blocks.
--}}
@use('App\Http\Controllers\Portal\Services\ShowServices')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ServiceWords')
<x-layouts.portal :title="ShowServices::TITLE">
    <x-page-header :title="ShowServices::TITLE">What you pay for beside your membership.</x-page-header>
    @include('admin.shared.done')
    @if ($faults->refusalFor(ShowServices::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowServices::FORM)" />
    @endif

    <x-card title="Yours" id="yoursTitle" testid="myServices" flush>
        @if ($holdingsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$holdingsRefused" /></div>
        @elseif ($holdings === [])
            <x-empty testid="noMyServices">You have no service now.</x-empty>
        @else
            <x-table label="Your services" :headings="['Service', 'Unit', 'Charged', 'Status', 'Paid through', 'Next', 'Actions']" actions>
                @foreach ($holdings as $holding)
                    <tr data-testid="myService">
                        <td>{{ $holding->serviceName }}</td>
                        <td data-testid="myServiceUnit">{{ $holding->unit !== null ? ServiceWords::unit($holding->unit) : '—' }}</td>
                        <td>{{ ServiceWords::term($holding->term) }}</td>
                        <td><span class="badge {{ ServiceWords::stateBadge($holding->state) }}">{{ ServiceWords::state($holding->state) }}</span></td>
                        <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                        <td data-testid="myServiceNext">{{ ServiceWords::next($holding) }}</td>
                        <td>
                            @if (ServiceWords::mayEnd($holding))
                                <x-confirm-action :id="'end'.$holding->id" testid="endMyService" label="End it" :title="'End '.$holding->serviceName.'?'" confirm="End it" small method="put"
                                                  :action="route('portal.services.end', ['serviceHoldingId' => $holding->id])">
                                    <p class="mb-0">You will not be charged for it again. It stays yours until {{ MembershipWords::day($holding->paidThrough, 'its first payment is made') }}, and nothing is paid back.</p>
                                </x-confirm-action>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>

    <x-card title="You can take" id="offeredTitle" testid="offeredServices" class="mt-3">
        @if ($servicesRefused !== null)
            <x-refusal :refusal="$servicesRefused" />
        @elseif ($services === [])
            <p class="mb-0 text-secondary" data-testid="noOfferedServices">There is nothing to take just now.</p>
        @else
            <ul class="list-unstyled mb-0">
                @foreach ($services as $service)
                    <li class="mb-3" data-testid="offeredService">
                        <h3 class="h4 mb-1">{{ $service->name }}</h3>
                        @if (ServiceWords::freeUnits($service) !== null)
                            <p class="mb-1 text-secondary" data-testid="offeredFree">{{ ServiceWords::freeUnits($service) }}</p>
                        @endif
                        @if (ServiceWords::noneFree($service))
                            <p class="mb-0" data-testid="offeredNoneFree">{{ ServiceWords::NONE_FREE }}</p>
                        @else
                            <div class="d-flex flex-wrap gap-2">
                                @foreach ($service->terms as $term)
                                    @if ($term->offered)
                                        <a class="btn btn-outline-primary" href="{{ route('portal.services.take', ['serviceId' => $service->id, 'serviceTermId' => $term->id]) }}" data-testid="takeService">Take it for {{ MembershipWords::price($term->price, $term->term) }}</a>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>
</x-layouts.portal>
