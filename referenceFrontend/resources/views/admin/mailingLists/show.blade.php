{{--
    One mailing list (App\Http\Controllers\Admin\MailingLists\ShowMailingList, MSG-3, MSG-4, MIG-25). Its
    actions lead, in the page's head: Edit, which opens the form in a modal, and Retire, while the list is
    in use and kept here; Take over from the import, while the import keeps it, when the head also says
    that nothing is sent to it until then. Each is drawn disabled where the person may not change the list
    (changeMailingList). Take over and Retire are "are you sure" boxes. Edit's save and both boxes redraw the head
    and the details in place (ShowMailingList::PARTS).

    The details say what the list is for, its type, the people a computed list follows ($people, its set's
    words with its record's name), whether the public may ask to join a subscribed list, when it was made
    and its status. The recipients card counts them, and lists each address with its person, a link to
    the person's page, where it has one ($members, a page of listMailingListMembers or its refusal), paged
    in place (ShowMailingList::RECIPIENTS). Where the person may not see who is on a list, the members
    are a record they are not shown: $members is null, and the card says so and draws no table.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Support\Admin\MailingListWords')
@php
    $keptHere = MailingListWords::keptHere($list);
    $imported = $list->retiredAt === null && $list->inCharge !== \App\ApiClient\MailingListCharge::System;
@endphp
<x-layouts.admin :title="$list->name">
    <div id="mailingListHead" data-mh-part>
        <x-page-header :title="$list->name" :back="route('admin.mailingLists.index')" back-label="Mailing lists">
            <x-slot:actions>
                @if ($keptHere)
                    <x-permitted-action operation="changeMailingList" label="Edit" testid="editMailingList">
                        <a class="btn btn-outline-primary" href="{{ route('admin.mailingLists.edit', ['mailingListId' => $list->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\MailingLists\ShowMailingList::PARTS }}" data-testid="editMailingList">Edit</a>
                    </x-permitted-action>
                    <x-permitted-action operation="changeMailingList" label="Retire" testid="retireMailingList">
                        <x-confirm-action id="retireMailingList" testid="retireMailingList" label="Retire" :title="'Retire '.$list->name.'?'" confirm="Retire" :target="\App\Http\Controllers\Admin\MailingLists\ShowMailingList::PARTS"
                                          :action="route('admin.mailingLists.retire', ['mailingListId' => $list->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $list->etag)">
                            <p class="mb-0">Nothing more is sent to it. It stays in the list as retired.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
                @if ($imported)
                    <x-permitted-action operation="changeMailingList" label="Take over from the import" testid="takeOverMailingList">
                        <x-confirm-action id="takeOverMailingList" testid="takeOverMailingList" label="Take over from the import" :title="'Take over '.$list->name.' from the import?'" confirm="Take over" tone="primary" :target="\App\Http\Controllers\Admin\MailingLists\ShowMailingList::PARTS"
                                          :action="route('admin.mailingLists.takeOver', ['mailingListId' => $list->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $list->etag)">
                            <p class="mb-0">From then on the list is kept here, and the import no longer changes it.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        </x-page-header>
        @if ($imported)
            <div class="alert alert-info" role="note" data-testid="mailingListImported">The import keeps this list. Nothing is sent to it until it is taken over.</div>
        @endif
    </div>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <x-card title="Details" id="mailingListDetailsTitle" part="mailingListDetails" testid="mailingListDetails">
                <dl class="row mb-0">
                    <dt class="col-5">Description</dt>
                    <dd class="col-7">{{ $list->description === '' ? '—' : $list->description }}</dd>
                    <dt class="col-5">Type</dt>
                    <dd class="col-7">{{ MailingListWords::type($list->type ?? '') }}</dd>
                    @if ($people !== null)
                        <dt class="col-5">People</dt>
                        <dd class="col-7" data-testid="mailingListPeople">{{ $people }}</dd>
                    @else
                        <dt class="col-5">Open to the public</dt>
                        <dd class="col-7" data-testid="mailingListOpenToPublic">{{ $list->openToPublic ? 'Yes' : 'No' }}</dd>
                    @endif
                    <dt class="col-5">Created</dt>
                    <dd class="col-7">{{ $moments->show($list->createdAt) }}</dd>
                    <dt class="col-5">Status</dt>
                    <dd class="col-7" data-testid="mailingListStatus">{{ MailingListWords::status($list) }}</dd>
                </dl>
            </x-card>
        </x-slot:side>
        <x-card title="Recipients" id="mailingListRecipientsTitle" part="mailingListRecipients" flush testid="mailingListRecipients">
            @if ($members === null)
                <x-empty testid="recipientsHidden">You can't see who is on this list.</x-empty>
            @elseif ($members instanceof \App\Support\Api\ShownRefusal)
                <div class="card-body"><x-refusal :refusal="$members" /></div>
            @else
                <div class="card-body pb-0"><p class="mb-2" data-testid="recipientsCount">{{ MailingListWords::recipients($list->size ?? 0) }}</p></div>
                @if ($members->items === [])
                    <x-empty testid="noRecipients">Nobody is on this list now.</x-empty>
                @else
                    <x-table label="Recipients" :headings="['Email address', 'Person']">
                        @foreach ($members->items as $member)
                            <tr data-testid="recipientRow">
                                <td>{{ $member->address }}</td>
                                <td>
                                    @if ($member->person !== null)
                                        <a href="{{ route('admin.people.show', ['personId' => $member->person->id]) }}">{{ $member->person->name }}</a>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Http\Controllers\Admin\MailingLists\ShowMailingList::RECIPIENTS" :cursor="$members->nextCursor" :filters="[]" label="Pages of the recipients" :footer="true" />
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
