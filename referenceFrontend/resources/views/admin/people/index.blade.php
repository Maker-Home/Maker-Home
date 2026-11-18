{{--
    The one list of people on the admin screens (App\Http\Controllers\Admin\People\ListPeople, ADM-1,
    D238), at the full width: memberships have no list of their own, so this list is the one filtered by
    standing and by plan. Over it stands the list's bar (<x-list-bar>, $bar), drawn from what the list
    declares: Views with its built-in views, the search, Sort, the filters shown from the start and Add
    filter, each choice a link, so they work with script off. The list is a table that stacks on a phone,
    paged by the API's cursor. A column beside the name is drawn only where the API answered its field for
    someone on the page, so nothing is shown that the person may not see: the plan and the paid-through
    day of the membership each member stands by, then the standing, each empty for a person no membership
    covers. Each row's link carries the list's address ($bar->from), so the person's page steps through
    the list as it stands. A person's page holds their membership. $people is null where the API refused,
    with $refusal then. New person opens in a modal, and is a page of its own with script off. The header
    offers Saved views and Export of the list's report, with the filters it takes ($reportFilters): the
    standing alone, each drawn disabled for a person who may not use it.
--}}
@use('App\Http\Controllers\Admin\People\ListPeople')
@use('App\Support\Admin\MembershipWords')
@php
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
    $firstPage = $cursor !== null ? route('admin.people.index', $kept) : null;
@endphp
<x-layouts.admin title="People">
    <x-page-header title="People">
        <x-slot:actions>
            <x-admin.list-report :report="ListPeople::REPORT" :filters="$reportFilters" :list="route('admin.people.index', [], false)" disabled-without />
            @if ($mayCreate)
                <a class="btn btn-primary" href="{{ route('admin.people.create') }}" data-mh-modal data-testid="newPerson">New person</a>
            @endif
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])

    <x-list-bar :bar="$bar" label="People" class="mb-3" />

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
                            <a href="{{ route('admin.people.show', ['personId' => $listed->id, ...$bar->from]) }}">{{ $listed->name }}</a>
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
