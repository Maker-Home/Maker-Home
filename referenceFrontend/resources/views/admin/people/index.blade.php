{{--
    The list of people (App\Http\Controllers\Admin\People\ListPeople, ADM-1): the search, the filters and
    the sort, each the operation's own, and the list paged by the API's cursor. $people is null where the
    API refused, with $refusal then.
--}}
@use('App\Support\Admin\Words')
@use('App\ApiClient\Standing')
@use('App\ApiClient\ListPeopleSort')
@php
    $kept = array_diff_key($filters, ['cursor' => true]);
    $yesNo = ['suspended' => 'Suspended', 'hasSignIn' => 'Has a sign-in', 'hasChatAccount' => 'Has a chat account'];
@endphp
<x-layouts.admin title="People">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col"><h1 class="page-title">People</h1></div>
            @if ($mayCreate)
                <div class="col-auto"><a class="btn btn-primary" href="{{ route('admin.people.create') }}">New person</a></div>
            @endif
        </div>
    </div>

    <section class="card mb-3" aria-labelledby="findTitle">
        <div class="card-header"><h2 class="card-title" id="findTitle">Find people</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.people.index') }}" data-testid="peopleFilters">
                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="search">Name or email</label>
                        <input type="search" class="form-control" id="search" name="search" value="{{ $filters['search'] ?? '' }}" autocomplete="off">
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="standing">Standing</label>
                        <select class="form-select" id="standing" name="standing">
                            <option value="">Any</option>
                            @foreach (Standing::cases() as $standing)
                                <option value="{{ $standing->value }}" @selected(($filters['standing'] ?? '') === $standing->value)>{{ Words::of($standing) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="sort">Sort by</label>
                        <select class="form-select" id="sort" name="sort">
                            <option value="">As the list comes</option>
                            @foreach (ListPeopleSort::cases() as $sort)
                                <option value="{{ $sort->value }}" @selected(($filters['sort'] ?? '') === $sort->value)>{{ Words::of($sort) }}{{ str_starts_with($sort->value, '-') ? ', last first' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($plans !== [])
                        <div class="col-12 col-md-6">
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
                        <div class="col-6 col-md-2">
                            <label class="form-label" for="{{ $name }}">{{ $label }}</label>
                            <select class="form-select" id="{{ $name }}" name="{{ $name }}">
                                <option value="">Either</option>
                                <option value="yes" @selected(($filters[$name] ?? '') === 'yes')>Yes</option>
                                <option value="no" @selected(($filters[$name] ?? '') === 'no')>No</option>
                            </select>
                        </div>
                    @endforeach
                </div>
                <div class="btn-list mt-3">
                    <button type="submit" class="btn btn-primary">Find</button>
                    <a class="btn btn-secondary" href="{{ route('admin.people.index') }}">Clear</a>
                </div>
            </form>
        </div>
    </section>

    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @else
        <section class="card" aria-labelledby="peopleTitle">
            <div class="card-header"><h2 class="card-title" id="peopleTitle">The roll</h2></div>
            @if ($people->items === [])
                <div class="card-body"><p class="mb-0" data-testid="noPeople">Nobody matches.</p></div>
            @else
                <div class="table-responsive" tabindex="0" role="region" aria-label="The people, which scroll sideways on a narrow screen">
                    <table class="table card-table table-vcenter" data-testid="people">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">Email</th>
                                <th scope="col">Suspended</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($people->items as $listed)
                                <tr>
                                    <td><a href="{{ route('admin.people.show', ['personId' => $listed->id]) }}">{{ $listed->name }}</a></td>
                                    <td>{{ $listed->email ?? '' }}</td>
                                    <td>
                                        @if ($listed->suspended === true)
                                            <span class="badge bg-danger-lt">Suspended</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <x-admin.pager footer :first="isset($filters['cursor']) ? route('admin.people.index', $kept) : null" :next="$people->nextCursor !== null ? route('admin.people.index', [...$kept, 'cursor' => $people->nextCursor]) : null" label="Pages of the roll" />
        </section>
    @endif
</x-layouts.admin>
