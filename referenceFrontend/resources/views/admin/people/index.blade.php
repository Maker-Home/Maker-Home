{{--
    The one list of people on the admin screens (App\Http\Controllers\Admin\People\ListPeople, ADM-1,
    D238), at the full width: memberships have no list of their own, so this list is the one filtered by
    standing and by plan. Over it stands the list's bar (<x-list-bar>, $bar), drawn from what the list
    declares: Views, with its built-in views and the saved views of the list's report; then one form with
    the search, the filters shown from the start, Sort and Add filter, sent by its one Apply, with script
    off as with it (assets/listBar.js only rewrites a pill's words, shows an added filter and stages Remove
    filter); then Clear all. A refusal of a saved view's Save view, Share, Unshare or Delete is
    shown above the bar. The list is a table that
    stacks on a phone, and on a wider screen scrolls sideways inside its card where its columns are wider than it, paged by the API's cursor. Each row leads with the display name. A column beside it is drawn only where the API answered its field for
    someone on the page, so nothing is shown that the person may not see: the legal name, the plan and the paid-through
    day of the membership each member stands by, then the standing, each empty for a person no membership
    covers. Each row's link carries the list's address ($bar->from), so the person's page steps through
    the list as it stands. A person's page holds their membership. $people is null where the API refused,
    with $refusal then. New person opens in a modal, and is a page of its own with script off; its save
    leads to the new person's page. It and Add the first person are drawn disabled for a person who may
    not add people.
--}}
@use('App\Support\Admin\MembershipWords')
@php
    $items = $people !== null ? $people->items : [];
    $answered = static fn (string $field): bool => array_filter($items, static fn ($listed): bool => $listed->{$field} !== null) !== [];
    $columns = array_filter([
        'legalName' => $answered('legalName') ? 'Legal name' : null,
        'plan' => $answered('plan') ? 'Plan' : null,
        'paidThrough' => $answered('paidThrough') ? 'Paid through' : null,
        'standing' => $answered('standing') ? 'Standing' : null,
        'email' => $answered('email') ? 'Email' : null,
        'phone' => $answered('phone') ? 'Phone' : null,
        'createdAt' => $answered('createdAt') ? 'Created' : null,
    ]);
    $firstPage = $cursor !== null ? route('admin.people.index', $kept) : null;
@endphp
<x-layouts.admin title="People">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="People">
        <x-slot:actions>
            <x-permitted-action operation="createPerson" label="New person" testid="newPerson"><a class="btn btn-primary" href="{{ route('admin.people.create') }}" data-mh-modal data-mh-page data-testid="newPerson">New person</a></x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])

    <x-list-bar :bar="$bar" label="People" class="mb-3" />

    <x-list-bar.results>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @elseif ($items === [])
            <div class="card">
                <x-empty icon="user" testid="noPeople">
                    {{ $filtered ? 'No results.' : 'Nobody is on record yet.' }}
                    @if ($filtered)
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.people.index') }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Show everyone</a></x-slot:action>
                    @else
                        <x-slot:action><x-permitted-action operation="createPerson" label="Add the first person" testid="addFirstPerson"><a class="btn btn-primary" href="{{ route('admin.people.create') }}" data-mh-modal data-mh-page data-testid="addFirstPerson">Add the first person</a></x-permitted-action></x-slot:action>
                    @endif
                </x-empty>
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" label="Pages of people" />
            </div>
        @else
            <div class="card">
                <x-table label="People" :headings="['Display name', ...array_values($columns)]" wide data-testid="people">
                    @foreach ($items as $listed)
                        <tr>
                            <td>
                                <a href="{{ route('admin.people.show', ['personId' => $listed->id, ...$bar->from]) }}">{{ $listed->displayName }}</a>
                                @if ($listed->suspended === true)
                                    <span class="badge bg-danger-lt ms-1">Suspended</span>
                                @endif
                            </td>
                            @isset($columns['legalName'])
                                <td>{{ $listed->legalName ?? '' }}</td>
                            @endisset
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
                <x-admin.pager :list="$people" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" :previous="$people->previousCursor !== null ? route('admin.people.index', [...$kept, 'cursor' => $people->previousCursor]) : null" :next="$people->nextCursor !== null ? route('admin.people.index', [...$kept, 'cursor' => $people->nextCursor]) : null" label="Pages of people" />
            </div>
        @endif
    </x-list-bar.results>
</x-layouts.admin>
