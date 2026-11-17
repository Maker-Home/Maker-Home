{{--
    The member's Services page (App\Http\Controllers\Portal\Items\ShowItems): $holdings are the services
    they hold, each with its unit and where it is, how often it is charged, its last paid day and what comes
    next, and End it, an "are you sure", for one that still runs; $items are the services members take
    themselves, each with its prices, how many units are free for one with numbered units, and a Take link for
    each price, or the server's words where no unit is free. A list the API refused says so in its place
    ($holdingsRefused, $itemsRefused). The sentence that says what was done, or a refusal, is at the top.
    Works with script switched off; on a phone each list is a stack of blocks.
--}}
@use('App\Http\Controllers\Portal\Items\ShowItems')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ItemWords')
<x-layouts.portal :title="ShowItems::TITLE">
    <x-page-header :title="ShowItems::TITLE">What you pay for beside your membership.</x-page-header>
    @include('admin.shared.done')
    @if ($faults->refusalFor(ShowItems::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowItems::FORM)" />
    @endif

    <x-card title="Yours" id="yoursTitle" testid="myItems" flush>
        @if ($holdingsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$holdingsRefused" /></div>
        @elseif ($holdings === [])
            <x-empty testid="noMyItems">You have no service now.</x-empty>
        @else
            <x-table label="Your services" :headings="['Service', 'Unit', 'Charged', 'Status', 'Paid through', 'Next', 'Actions']" actions>
                @foreach ($holdings as $holding)
                    <tr data-testid="myItem">
                        <td>{{ $holding->itemName }}</td>
                        <td data-testid="myItemUnit">{{ $holding->unit !== null ? ItemWords::unit($holding->unit) : '—' }}</td>
                        <td>{{ ItemWords::term($holding->term) }}</td>
                        <td><span class="badge {{ ItemWords::stateBadge($holding->state) }}">{{ ItemWords::state($holding->state) }}</span></td>
                        <td>{{ MembershipWords::day($holding->paidThrough) }}</td>
                        <td data-testid="myItemNext">{{ ItemWords::next($holding) }}</td>
                        <td>
                            @if (ItemWords::mayEnd($holding))
                                <x-confirm-action :id="'end'.$holding->id" testid="endMyItem" label="End it" :title="'End '.$holding->itemName.'?'" confirm="End it" small method="put"
                                                  :action="route('portal.items.end', ['recurringItemId' => $holding->id])">
                                    <p class="mb-0">You will not be charged for it again. It stays yours until {{ MembershipWords::day($holding->paidThrough, 'its first payment is made') }}, and nothing is refunded.</p>
                                </x-confirm-action>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>

    <x-card title="You can take" id="offeredTitle" testid="offeredItems" class="mt-3">
        @if ($itemsRefused !== null)
            <x-refusal :refusal="$itemsRefused" />
        @elseif ($items === [])
            <p class="mb-0 text-secondary" data-testid="noOfferedItems">There is nothing to take just now.</p>
        @else
            <ul class="list-unstyled mb-0">
                @foreach ($items as $item)
                    <li class="mb-3" data-testid="offeredItem">
                        <h3 class="h4 mb-1">{{ $item->name }}</h3>
                        @if (ItemWords::freeUnits($item) !== null)
                            <p class="mb-1 text-secondary" data-testid="offeredFree">{{ ItemWords::freeUnits($item) }}</p>
                        @endif
                        @if (ItemWords::noneFree($item))
                            <p class="mb-0" data-testid="offeredNoneFree">{{ ItemWords::NONE_FREE }}</p>
                        @else
                            <div class="d-flex flex-wrap gap-2">
                                @foreach ($item->terms as $term)
                                    @if ($term->offered)
                                        <a class="btn btn-outline-primary" href="{{ route('portal.items.take', ['itemId' => $item->id, 'itemPriceId' => $term->id]) }}" data-testid="takeItem">Take it for {{ MembershipWords::price($term->price, $term->term) }}</a>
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
