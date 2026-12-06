{{--
    Assign to… (App\Http\Controllers\Admin\Queues\FindQueueItemAssignee, QUE-2), from a row's More: a search
    of the roll for the person to assign the item to. The box is Name or email with Search, sent to this page
    with the list's assignee, order and cursor ($kept); each person found ($found, a page of listPeople, null
    before a search) is named, with their email address where the API answers it, and Assign, a form that
    assigns the item to them with its version tag and goes back to the queue's page, where a refusal is drawn
    in the item's row. A refused search is shown under the box, in the server's words.

    The queue opens it in a modal that stays open while a search, or a page of the people found, is drawn in
    it (data-mh-modal-stays); Assign leads back to the queue. With script off it is a page of its own, and
    Cancel leads back to the queue.
--}}
@use('App\Http\Controllers\Admin\Queues\FindQueueItemAssignee')
@use('App\Http\Controllers\Admin\Queues\QueueItemForm')
@php($back = route('admin.queues.show', ['queueKey' => $queue->value, ...$kept]))
@php($queueRole = [\App\ApiClient\Relationship::QueueRole])
<x-layouts.admin :title="FindQueueItemAssignee::TITLE" width="reading">
    <section class="mh-modal-page" data-mh-modal-body data-mh-modal-stays data-mh-modal-title="{{ FindQueueItemAssignee::TITLE }}" data-mh-modal-title-id="findAssigneeTitle" aria-labelledby="findAssigneeTitle" data-testid="findAssigneeBody">
        <x-notices />
        <x-modal-header :title="FindQueueItemAssignee::TITLE" id="findAssigneeTitle" />
        <x-card title="Find a person" id="findTitle">
            <form method="get" action="{{ route('admin.queues.findAssignee', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" role="search" aria-label="Find a person" data-mh-target="findResults">
                @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                <x-field field="find" :name="FindQueueItemAssignee::FIND" id="find" label="Name or email" type="search" width="long" :value="$find ?? ''" autocomplete="off">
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
                                <li class="list-group-item d-flex flex-wrap align-items-center gap-2" data-testid="foundPerson">
                                    <span class="me-auto">
                                        <x-person-link :id="$person->id" :name="$person->displayName" :photo-url="$person->photoUrl" size="md" :href="false" />
                                        @if (is_string($person->email))
                                            <span class="text-secondary d-block">{{ $person->email }}</span>
                                        @endif
                                    </span>
                                    <form method="post" action="{{ route('admin.queues.assign', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" class="m-0" data-mh-page>
                                        @csrf
                                        <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), QueueItemForm::name('row', $item->id), $item->etag)" />
                                        @foreach ($kept as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
                                        <input type="hidden" name="personId" value="{{ $person->id }}">
                                        <x-button small :of="$person->displayName" testid="assignThisPerson" operation="setQueueItemAssignee" :relationships="$queueRole">Assign</x-button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-admin.pager target="foundList" :list="$found" :cursor="$found->nextCursor" :name="FindQueueItemAssignee::FOUND_CURSOR" :filters="[FindQueueItemAssignee::FIND, ...array_keys($kept)]" label="Pages of the people found" :footer="true" />
                </x-card>
            @endif
        </div>
        <footer class="mh-modal__actions">
            <x-button variant="link" :href="$back" data-mh-modal-close>Cancel</x-button>
        </footer>
    </section>
</x-layouts.admin>
