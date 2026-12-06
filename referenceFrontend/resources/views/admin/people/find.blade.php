{{--
    The search an act on one person starts from (App\Http\Controllers\Admin\People\PersonSearch): Add guardian
    or Merge records ($title), for $person; or, with $person null, Find a person for the Guardian group of a
    new person's page (App\Http\Controllers\Admin\People\FindNewGuardian), whose act is Pick. The box is Name or email with Search, sent to the page's own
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

    For a new person ($act FindNewGuardian::ACT) each person found is named as a link to New person with them
    as the guardian ($links, by the person's id), marked as a pick (data-mh-person-pick) for the group's field:
    with script public/assets/newPerson.js puts them in the group and closes the modal, sending nothing, and
    with script off the link opens New person with them in it. Cancel leads back to New person.
--}}
@use('App\Http\Controllers\Admin\People\CreatePerson')
@use('App\Http\Controllers\Admin\People\FindGuardian')
@use('App\Http\Controllers\Admin\People\FindNewGuardian')
@use('App\Http\Controllers\Admin\People\PersonSearch')
<x-layouts.admin :title="$title" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ $title }}" data-mh-modal-title-id="personSearchTitle" aria-labelledby="personSearchTitle" data-testid="personSearchBody">
        <x-modal-header :title="$title" id="personSearchTitle">
            <p class="mh-modal__line">{{ $person !== null ? 'For '.$person->displayName.'.' : "The new person's guardian." }}</p>
        </x-modal-header>
        <x-card title="Find a person" id="findTitle" class="mb-3">
            <form method="get" action="{{ $person !== null ? route($route, ['personId' => $person->id]) : route($route) }}" role="search" aria-label="Find a person" data-mh-target="findResults">
                @foreach (\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                <x-field field="find" :name="PersonSearch::FIND" id="find" label="Name or email" type="search" width="long" :value="$find ?? ''" autocomplete="off">
                    <x-slot:suffix><x-button variant="primary">Search</x-button></x-slot:suffix>
                </x-field>
            </form>
        </x-card>
        <div id="findResults" data-mh-part>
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
                                @continue($other->id === $person?->id)
                                <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="foundPerson">
                                    <span class="me-auto">
                                        @if ($act === FindNewGuardian::ACT)
                                            <x-person-link :id="$other->id" :name="$other->displayName" :photo-url="$other->photoUrl" size="md" :href="$links[$other->id]" data-mh-person-pick :data-field="CreatePerson::GUARDIAN_FIELD" :data-id="$other->id" :data-name="$other->displayName" data-testid="pickPerson" />
                                        @else
                                            <x-person-link :id="$other->id" :name="$other->displayName" :photo-url="$other->photoUrl" size="md" />
                                        @endif
                                        @if (is_string($other->email))
                                            <span class="text-secondary d-block">{{ $other->email }}</span>
                                        @endif
                                    </span>
                                    @if ($act === FindGuardian::ACT)
                                        <form method="post" action="{{ route('admin.people.guardians.add', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())]) }}" data-mh-target="foundList">
                                            @csrf
                                            @foreach (\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                                            <input type="hidden" name="guardianPersonId" value="{{ $other->id }}">
                                            <input type="hidden" name="{{ PersonSearch::FIND }}" value="{{ $find }}">
                                            <x-button small>Add</x-button>
                                        </form>
                                    @elseif ($act !== FindNewGuardian::ACT)
                                        <x-button small :href="route('admin.people.merge', ['personId' => $person->id, 'mergedPersonId' => $other->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())])">Review</x-button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-admin.pager target="foundList" :list="$found" :cursor="$found->nextCursor" :name="PersonSearch::CURSOR" :filters="[PersonSearch::FIND]" label="Pages of the people found" :footer="true" />
                </x-card>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="$person !== null ? route('admin.people.show', ['personId' => $person->id, ...\App\Support\Admin\Lists\OpenedFrom::keptOrSent(request())]) : route('admin.people.create')" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
