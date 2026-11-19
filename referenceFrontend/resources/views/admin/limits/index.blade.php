{{--
    Who is over a rate limit now (App\Http\Controllers\Admin\Limits\ListRateLimitHits), filtered by the
    type of limit with plain choices that are links, a page at a time, each limit and what it counts by
    in words. The choices and Show all limits redraw the choices, #limitChips, and the list, #hitsList, in
    place. Public checkout, in the header, is drawn disabled, with the kit's sentence, for a person who
    lacks the permission to manage it. On a phone the table stacks.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    use App\ApiClient\RateLimitClass;
    use App\Support\Admin\LimitWords;
    $chips = [['label' => 'All', 'href' => route('admin.limits.index'), 'current' => $rateLimitClass === null]];
    foreach (RateLimitClass::cases() as $class) {
        $chips[] = ['label' => LimitWords::limit($class), 'href' => route('admin.limits.index', ['rateLimitClass' => $class->value]), 'current' => $rateLimitClass === $class->value];
    }
@endphp
<x-layouts.admin title="Limits">
    <x-page-header title="Limits">Who has made too many attempts now, and when each can try again.
        <x-slot:actions>
            <a class="btn btn-outline-secondary" href="{{ route('admin.limits.blocked') }}">Blocked IP addresses</a>
            <x-permitted-action :when="app(\App\Services\Admin\CurrentPerson::class)->holds(\App\ApiClient\PermissionKey::SystemCheckoutManage)" label="Public checkout" testid="toPublicCheckout">
                <a class="btn btn-outline-secondary" href="{{ route('admin.limits.checkout') }}" data-testid="toPublicCheckout">Public checkout</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <x-chips id="limitChips" data-mh-part label="Show by limit type" :chips="$chips" target="limitChips hitsList" class="mb-3" data-testid="limitFilters" />
    <section id="hitsList" data-mh-part class="card" aria-labelledby="hitsTitle" data-testid="rateLimitHits">
        <div class="card-header"><h2 class="card-title" id="hitsTitle">Over a limit now</h2></div>
        @if ($hits->items === [])
            <div class="card-body">
                <x-empty testid="noHits">
                    Nobody is over a limit now.
                    @if ($rateLimitClass !== null)
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.limits.index') }}" data-mh-target="limitChips hitsList">Show all limits</a></x-slot:action>
                    @endif
                </x-empty>
            </div>
        @else
            <x-table label="Who is over a limit" :headings="['Who or what', 'Limit', 'Per', 'Since', 'Can try again in']">
                @foreach ($hits->items as $hit)
                    <tr>
                        <td class="text-break"><code>{{ $hit->subject }}</code></td>
                        <td>{{ LimitWords::limit($hit->rateLimitClass) }}</td>
                        <td>{{ LimitWords::countedBy($hit->countedBy) }}</td>
                        <td>{{ $moments->show($hit->limitedSince) }}</td>
                        <td>{{ LimitWords::wait($hit->waitSeconds) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="hitsList" :cursor="$hits->nextCursor" label="Pages of who is over a limit" footer />
    </section>
</x-layouts.admin>
