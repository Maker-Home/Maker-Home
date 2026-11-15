{{--
    The list of people (App\Http\Controllers\Admin\People\ListPeople, ADM-1), at the full width: the
    search, which stays in view on a phone, the filters as plain choices, folded under "Filters" on a
    phone, and the list as a table that stacks on a phone, paged by the API's cursor. Each search,
    filter and sort is the operation's own. A column beside the name is drawn only where the API
    answered its field for someone on the page, so nothing is shown that the person may not see.
    $people is null where the API refused, with $refusal then. New person opens in a modal, and is a
    page of its own with script off.
--}}
@use('App\ApiClient\PersonSort')
@use('App\ApiClient\Standing')
@use('App\Http\Controllers\Admin\People\ListPeople')
@php
    $kept = array_diff_key($filters, ['cursor' => true]);
    $yesNo = ['suspended' => 'Suspended', 'hasSignIn' => 'Can sign in', 'hasChatAccount' => 'Has a chat account'];
    $sorts = ['' => 'Default order'];
    foreach (PersonSort::cases() as $sort) {
        $sorts[$sort->value] = match ($sort) {
            PersonSort::Name => 'Name, A to Z',
            PersonSort::MinusName => 'Name, Z to A',
            PersonSort::CreatedAt => 'Oldest record first',
            PersonSort::MinusCreatedAt => 'Newest record first',
        };
    }
    $standings = ['' => 'Any'];
    foreach (Standing::cases() as $standing) {
        $standings[$standing->value] = match ($standing) {
            Standing::Pending => 'Not started',
            Standing::Good => 'Good standing',
            Standing::Grace => 'Payment late (grace period)',
            Standing::Lapsed => 'Lapsed',
            Standing::Paused => 'Paused',
            Standing::Suspended => 'Suspended',
            Standing::Ended => 'Ended',
        };
    }
    $active = count(array_intersect_key($filters, array_flip(['standing', 'planId', ...ListPeople::YES_OR_NO])));
    $filtered = $active > 0 || isset($filters['search']);
    $items = $people !== null ? $people->items : [];
    $answered = static fn (string $field): bool => array_filter($items, static fn ($listed): bool => $listed->{$field} !== null) !== [];
    $columns = array_filter([
        'standing' => $answered('standing') ? 'Standing' : null,
        'email' => $answered('email') ? 'Email for messages' : null,
        'phone' => $answered('phone') ? 'Phone' : null,
        'createdAt' => $answered('createdAt') ? 'On record since' : null,
    ]);
    $firstPage = isset($filters['cursor']) ? route('admin.people.index', $kept) : null;
@endphp
<x-layouts.admin title="People">
    <x-page-header title="People">
        @if ($mayCreate)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.people.create') }}" data-mh-modal data-testid="newPerson">New person</a>
            </x-slot:actions>
        @endif
    </x-page-header>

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

    <x-filters :action="route('admin.people.index')" id="peopleFilters" :active="$active" label="Filter the people" data-testid="peopleFilters">
        @isset($filters['search'])
            <input type="hidden" name="search" value="{{ $filters['search'] }}">
        @endisset
        <x-choices name="standing" label="Standing" :choices="$standings" :value="$filters['standing'] ?? ''" />
        @if ($plans !== [])
            <div>
                <label class="form-label" for="planId">Plan</label>
                <select class="form-select" id="planId" name="planId">
                    <option value="">Any</option>
                    @foreach ($plans as $plan)
                        <option value="{{ $plan->id }}" @selected(($filters['planId'] ?? '') === $plan->id)>{{ $plan->name }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        @foreach ($yesNo as $name => $label)
            <x-choices :name="$name" :label="$label" :choices="['' => 'Any', 'yes' => 'Yes', 'no' => 'No']" :value="$filters[$name] ?? ''" />
        @endforeach
        <x-choices name="sort" label="Order" :choices="$sorts" :value="$filters['sort'] ?? ''" />
    </x-filters>

    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @elseif ($items === [])
        <div class="card">
            <x-empty icon="user" testid="noPeople">
                {{ $filtered ? 'Nobody matches.' : 'Nobody is on record yet.' }}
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
