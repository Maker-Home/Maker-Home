{{--
    Find a person, for a list's filter of a person (App\Http\Controllers\Admin\Lists\FindListPerson, ADM-1):
    a search of the roll, which the filter's pill on the list's bar opens in a modal. The box is Name or
    email with Search, sent to this page with the list's address ($from) and the filter's field ($field);
    each person found ($found, a page of listPeople, null before a search) is named, with their email
    address where the API answers it, as a link to the list with the field set to them ($links, by the
    person's id). A refused search is shown under the box, in the server's words.

    It stays open in the modal while a search, or a page of the people found, is drawn in it
    (data-mh-modal-stays). With script, assets/listBar.js takes the press of a person: it puts them in the
    pill as its chosen radio, rewrites the pill's words and closes the modal, sending nothing, so the bar's
    one Apply sends it. With script off it is a page of its own, a person's link opens the list with them
    set, and Cancel leads back to the list ($back).
--}}
@use('App\Http\Controllers\Admin\Lists\FindListPerson')
@use('App\Support\Admin\Lists\ListAddress')
<x-layouts.admin :title="FindListPerson::TITLE" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindListPerson::TITLE }}" data-mh-modal-title-id="findListPersonTitle" aria-labelledby="findListPersonTitle" data-testid="findListPersonBody">
        <x-notices />
        <header class="mh-modal__header">
            <h1 class="mh-modal__title" id="findListPersonTitle">{{ FindListPerson::TITLE }}</h1>
        </header>
        <x-card title="Find a person" id="findTitle">
            <form method="get" action="{{ route('admin.listViews.people') }}" role="search" aria-label="Find a person" data-mh-target="findResults">
                <input type="hidden" name="{{ ListAddress::FIELD }}" value="{{ $from }}">
                <input type="hidden" name="{{ FindListPerson::FIELD }}" value="{{ $field }}">
                <x-field field="find" :name="FindListPerson::FIND" id="find" label="Name or email" type="search" width="long" :value="$find ?? ''" autocomplete="off">
                    <x-slot:suffix><x-button variant="primary">Search</x-button></x-slot:suffix>
                </x-field>
            </form>
        </x-card>
        <div id="findResults" data-mh-part>
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
            @if ($found !== null)
                <x-card title="Results" id="foundTitle" part="foundList" testid="found" flush>
                    @if ($found->items === [])
                        <x-empty icon="user">No results.</x-empty>
                    @else
                        <ul class="list-group list-group-flush">
                            @foreach ($found->items as $person)
                                <li class="list-group-item" data-testid="foundPerson">
                                    <a href="{{ $links[$person->id] }}" data-mh-person-pick data-field="{{ $field }}" data-id="{{ $person->id }}" data-name="{{ $person->displayName }}" data-testid="pickPerson">{{ $person->displayName }}</a>
                                    @if (is_string($person->email))
                                        <span class="text-secondary d-block">{{ $person->email }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-admin.pager target="foundList" :list="$found" :cursor="$found->nextCursor" :name="FindListPerson::CURSOR" :filters="[ListAddress::FIELD, FindListPerson::FIELD, FindListPerson::FIND]" label="Pages of the people found" :footer="true" />
                </x-card>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="$back" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
