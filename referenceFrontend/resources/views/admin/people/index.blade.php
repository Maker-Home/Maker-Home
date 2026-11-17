{{--
    The one list of people on the admin screens (App\Http\Controllers\Admin\People\ListPeople, ADM-1,
    D238), at the full width: memberships have no list of their own, so this list is the one filtered by
    standing and by plan. The search stays in view on a phone; the standing, the plan and the order are
    rows of chips over the list, each a link that sets or drops one word of the address, so there is
    nothing to submit and they work with script off; the yes-or-no filters are plain choices, folded under
    "Filters" on a phone. The list is a table that stacks on a phone, paged by the API's cursor. Each
    search, filter and sort is the operation's own. A column beside the name is drawn only where the API
    answered its field for someone on the page, so nothing is shown that the person may not see: the plan
    and the paid-through day of the membership each member stands by, then the standing, each empty for a
    person no membership covers. A person's page holds their membership. $people is null where the API refused, with $refusal then. New
    person opens in a modal, and is a page of its own with script off. The header offers Saved views and
    Export of the list's report, with the filters it takes ($reportFilters): the standing alone.
--}}
@use('App\ApiClient\PersonSort')
@use('App\ApiClient\Standing')
@use('App\Http\Controllers\Admin\People\ListPeople')
@use('App\Support\Admin\MembershipWords')
@php
    $kept = array_diff_key($filters, ['cursor' => true]);
    $yesNo = ['suspended' => 'Suspended', 'hasSignIn' => 'Can sign in', 'hasChatAccount' => 'Has a chat account'];
    $with = static fn (string $name, ?string $value): string => route('admin.people.index', array_filter([...$kept, $name => $value], static fn (?string $word): bool => $word !== null));
    $standingChips = [['label' => 'All', 'href' => $with('standing', null), 'current' => ! isset($filters['standing'])]];
    foreach (Standing::cases() as $standing) {
        $standingChips[] = ['label' => MembershipWords::standing($standing), 'href' => $with('standing', $standing->value), 'current' => ($filters['standing'] ?? null) === $standing->value];
    }
    $planChips = [];
    if ($plans !== []) {
        $planChips[] = ['label' => 'All plans', 'href' => $with('planId', null), 'current' => ! isset($filters['planId'])];
        foreach ($plans as $plan) {
            $planChips[] = ['label' => $plan->name, 'href' => $with('planId', $plan->id), 'current' => ($filters['planId'] ?? null) === $plan->id];
        }
    }
    $sortChips = [['label' => 'Default', 'href' => $with('sort', null), 'current' => ! isset($filters['sort'])]];
    foreach (PersonSort::cases() as $sort) {
        $sortChips[] = ['label' => match ($sort) {
            PersonSort::Name => 'Name, A to Z',
            PersonSort::MinusName => 'Name, Z to A',
            PersonSort::CreatedAt => 'Oldest record first',
            PersonSort::MinusCreatedAt => 'Newest record first',
        }, 'href' => $with('sort', $sort->value), 'current' => ($filters['sort'] ?? null) === $sort->value];
    }
    $active = count(array_intersect_key($filters, array_flip(ListPeople::YES_OR_NO)));
    $filtered = $active > 0 || isset($filters['search']) || isset($filters['standing']) || isset($filters['planId']);
    $items = $people !== null ? $people->items : [];
    $answered = static fn (string $field): bool => array_filter($items, static fn ($listed): bool => $listed->{$field} !== null) !== [];
    $columns = array_filter([
        'plan' => $answered('plan') ? 'Plan' : null,
        'paidThrough' => $answered('paidThrough') ? 'Paid through' : null,
        'standing' => $answered('standing') ? 'Standing' : null,
        'email' => $answered('email') ? 'Email for messages' : null,
        'phone' => $answered('phone') ? 'Phone' : null,
        'createdAt' => $answered('createdAt') ? 'Created' : null,
    ]);
    $firstPage = isset($filters['cursor']) ? route('admin.people.index', $kept) : null;
@endphp
<x-layouts.admin title="People">
    <x-page-header title="People">
        <x-slot:actions>
            <x-admin.list-report :report="ListPeople::REPORT" :filters="$reportFilters" :list="route('admin.people.index', [], false)" />
            @if ($mayCreate)
                <a class="btn btn-primary" href="{{ route('admin.people.create') }}" data-mh-modal data-testid="newPerson">New person</a>
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])

    <form method="get" action="{{ route('admin.people.index') }}" class="mb-3" role="search" aria-label="Find people" data-testid="peopleSearch">
        <label class="form-label" for="search">Name or email</label>
        <div class="input-group">
            <input type="search" class="form-control" id="search" name="search" value="{{ $filters['search'] ?? '' }}" autocomplete="off">
            <button type="submit" class="btn btn-primary">Find</button>
        </div>
        @foreach (array_diff_key($kept, ['search' => true]) as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
    </form>

    <div class="mb-3" data-testid="peopleChips">
        <x-chips label="Standing" :chips="$standingChips" class="mb-2" data-testid="standingChips" />
        @if ($planChips !== [])
            <x-chips label="Plan" :chips="$planChips" class="mb-2" data-testid="planChips" />
        @elseif (isset($filters['planId']))
            <p class="mb-2" data-testid="planFilter">Showing the people on one plan. <a href="{{ $with('planId', null) }}">Show everyone</a></p>
        @endif
        <x-chips label="Sort by" :chips="$sortChips" data-testid="sortChips" />
    </div>

    <x-filters :action="route('admin.people.index')" id="peopleFilters" :active="$active" label="Filter the people" data-testid="peopleFilters">
        @foreach (array_intersect_key($kept, array_flip(['search', 'standing', 'planId', 'sort'])) as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        @foreach ($yesNo as $name => $label)
            <x-choices :name="$name" :label="$label" :choices="['' => 'All', 'yes' => 'Yes', 'no' => 'No']" :value="$filters[$name] ?? ''" />
        @endforeach
    </x-filters>

    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @elseif ($items === [])
        <div class="card">
            <x-empty icon="user" testid="noPeople">
                {{ $filtered ? 'No results.' : 'Nobody is on record yet.' }}
                @if ($filtered)
                    <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.people.index') }}">Show everyone</a></x-slot:action>
                @elseif ($mayCreate)
                    <x-slot:action><a class="btn btn-primary" href="{{ route('admin.people.create') }}" data-mh-modal>Add the first person</a></x-slot:action>
                @endif
            </x-empty>
            <x-admin.pager footer :first="$firstPage" label="Pages of people" />
        </div>
    @else
        <div class="card">
            <x-table label="People" :headings="['Name', ...array_values($columns)]" data-testid="people">
                @foreach ($items as $listed)
                    <tr>
                        <td>
                            <a href="{{ route('admin.people.show', ['personId' => $listed->id]) }}">{{ $listed->name }}</a>
                            @if ($listed->suspended === true)
                                <span class="badge bg-danger-lt ms-1">Suspended</span>
                            @endif
                        </td>
                        @isset($columns['plan'])
                            <td>{{ $listed->plan?->name ?? '' }}</td>
                        @endisset
                        @isset($columns['paidThrough'])
                            <td>{{ $listed->paidThrough === null ? '' : MembershipWords::day($listed->paidThrough) }}</td>
                        @endisset
                        @isset($columns['standing'])
                            <td>@if ($listed->standing !== null)@include('admin.people.standing', ['standing' => $listed->standing])@endif</td>
                        @endisset
                        @isset($columns['email'])
                            <td>{{ $listed->email ?? '' }}</td>
                        @endisset
                        @isset($columns['phone'])
                            <td data-minor>{{ $listed->phone ?? '' }}</td>
                        @endisset
                        @isset($columns['createdAt'])
                            <td data-minor>@if ($listed->createdAt !== null)<x-moment :at="$listed->createdAt" />@endif</td>
                        @endisset
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager footer :first="$firstPage" :next="$people->nextCursor !== null ? route('admin.people.index', [...$kept, 'cursor' => $people->nextCursor]) : null" label="Pages of people" />
        </div>
    @endif
</x-layouts.admin>
