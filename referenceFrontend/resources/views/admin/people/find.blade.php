{{--
    The search an act on one person starts from (App\Http\Controllers\Admin\People\PersonSearch): Add guardian
    or Merge records ($title), for $person. The box is Name or email with Search, sent to the page's own
    $route. Each person found ($found, a page of listPeople, null before a search) is a link to their page,
    with their email address where the API answers it, so two people of one name are told apart, and the
    act ($act): Add, which makes them the person's guardian, or Review, which opens the page that compares
    and merges the two records. The person themselves is not offered. A refused search is shown under the
    box, in the server's words, and a refused Add in the results, which Add names (public/assets/parts.js):
    a refusal is drawn there in place, and a guardian added leads to the person's page.

    The person's page opens it in a modal that stays open while a search, or a page of the people found,
    is drawn in it (data-mh-modal-stays): Add closes it and redraws the Guardians card under it, and
    Review leaves it for the page that compares the two records. With script off it is a page of its
    own, and Cancel leads back to the person.
--}}
@use('App\Http\Controllers\Admin\People\FindGuardian')
@use('App\Http\Controllers\Admin\People\PersonSearch')
<x-layouts.admin :title="$title" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="personSearchTitle" aria-labelledby="personSearchTitle" data-testid="personSearchBody">
        <header class="mh-modal__header">
            <h1 class="mh-modal__title" id="personSearchTitle">{{ $title }}</h1>
            <p class="mh-modal__line">For {{ $person->displayName }}.</p>
        </header>
        <x-card title="Find a person" id="findTitle" class="mb-3">
            <form method="get" action="{{ route($route, ['personId' => $person->id]) }}" role="search" aria-label="Find a person">
                <label class="form-label" for="find">Name or email</label>
                <div class="input-group">
                    <input type="search" class="form-control" id="find" name="{{ PersonSearch::FIND }}" value="{{ $find ?? '' }}" autocomplete="off">
                    <button type="submit" class="btn btn-primary">Search</button>
                </div>
            </form>
        </x-card>
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
        @endif
        @if ($found === null)
            @include('admin.shared.formRefusal', ['form' => 'guardians', 'asNotice' => true])
        @else
            <x-card title="Results" id="foundTitle" part="foundList" testid="found" flush>
                @if ($faults->refusalFor('guardians') !== null)
                    <div class="card-body">@include('admin.shared.formRefusal', ['form' => 'guardians'])</div>
                @endif
                @if ($found->items === [])
                    <x-empty icon="user">No results.</x-empty>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($found->items as $other)
                            @continue($other->id === $person->id)
                            <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="foundPerson">
                                <span class="me-auto">
                                    <a href="{{ route('admin.people.show', ['personId' => $other->id]) }}">{{ $other->displayName }}</a>
                                    @if (is_string($other->email))
                                        <span class="text-secondary d-block">{{ $other->email }}</span>
                                    @endif
                                </span>
                                @if ($act === FindGuardian::ACT)
                                    <form method="post" action="{{ route('admin.people.guardians.add', ['personId' => $person->id]) }}" data-mh-target="foundList">
                                        @csrf
                                        <input type="hidden" name="guardianPersonId" value="{{ $other->id }}">
                                        <input type="hidden" name="{{ PersonSearch::FIND }}" value="{{ $find }}">
                                        <button type="submit" class="btn btn-outline-primary btn-sm">Add</button>
                                    </form>
                                @else
                                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.people.merge', ['personId' => $person->id, 'mergedPersonId' => $other->id]) }}">Review</a>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                <x-admin.pager target="foundList" :cursor="$found->nextCursor" :name="PersonSearch::CURSOR" :filters="[PersonSearch::FIND]" label="Pages of the people found" :footer="true" />
            </x-card>
        @endif
        <footer class="mh-modal__actions">
            <a class="btn btn-link" href="{{ route('admin.people.show', ['personId' => $person->id]) }}" data-mh-modal-close>Cancel</a>
        </footer>
    </section>
</x-layouts.admin>
