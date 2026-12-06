{{--
    Finding the person an admin registers for an event (App\Http\Controllers\Admin\Events\FindRegistrant):
    each found by name, with the email address beside it where the API answers it, so two people of one
    name are told apart. A person found opens the form that registers them. The event's page opens this
    page in a modal that stays open while a search, a page of the people found, or that form is drawn in
    it (data-mh-modal-stays); the form's save closes it and redraws the registrations on the page under
    it. With script off each is a page of its own, and Cancel leads back to the event.
--}}
<x-layouts.admin title="Add a person" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="Add a person" data-mh-modal-title-id="findRegistrantTitle" aria-labelledby="findRegistrantTitle" data-testid="findRegistrantBody">
        <x-notices />
        <x-modal-header title="Add a person" id="findRegistrantTitle">
            <p class="mh-modal__line">Find the person first.</p>
        </x-modal-header>
        <x-card title="Find the person" id="findTitle" class="mb-3">
            <form method="get" action="{{ route('admin.events.registrations.people', ['eventId' => $eventId]) }}" role="search" data-mh-target="findResults">
                @foreach (\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request()) as $keptField => $keptValue)
                    <input type="hidden" name="{{ $keptField }}" value="{{ $keptValue }}">
                @endforeach
                <x-field field="search" id="search" label="Name or email address" type="search" width="long" :value="$search ?? ''" hint="At least 2 letters." minlength="2" maxlength="100">
                    <x-slot:suffix><x-button variant="primary">Find</x-button></x-slot:suffix>
                </x-field>
            </form>
        </x-card>
        <div id="findResults" data-mh-part>
            @if ($refusal !== null)
                <x-refusal :refusal="$refusal" />
            @endif
            @if ($people !== null)
                <x-card title="Found" id="foundTitle" part="foundList" testid="peopleFound" flush>
                    @if ($people->items === [])
                        <x-empty icon="user">No results.</x-empty>
                    @else
                        <div class="list-group list-group-flush">
                            @foreach ($people->items as $person)
                                <a class="list-group-item list-group-item-action" href="{{ route('admin.events.registrations.new', ['eventId' => $eventId, 'personId' => $person->id, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())]) }}" data-mh-modal data-mh-page data-testid="personFound">
                                    <x-person-link :id="$person->id" :name="$person->displayName" :photo-url="$person->photoUrl" size="md" :href="false" />
                                    @if ($person->email !== null)
                                        <span class="text-secondary d-block">{{ $person->email }}</span>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    @endif
                    <x-admin.pager target="foundList" :list="$people" :cursor="$people->nextCursor" label="Pages of the people found" :footer="true" />
                </x-card>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="route('admin.events.show', ['eventId' => $eventId, ...\App\Http\Controllers\Admin\Courses\ChangeCourse::listOf(request())])" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
