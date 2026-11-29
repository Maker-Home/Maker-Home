{{--
    One mailing list, a page that is its form (App\Http\Controllers\Admin\MailingLists\ShowMailingList, MSG-3, MSG-4,
    MIG-25, ADM-1, D317). Under its head (<x-record-head>, the part #mailingListHead), which stays in view: the way
    back and stepping ($steps), its name, and in the head's line its status in its tone; Save, which sends the
    form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person may not change
    lists (changeMailingList); and More. A list kept here ($keptHere) has Save and holds Delete in More; a list
    the import keeps ($imported) has no Save, its fields drawn disabled under the line that the import keeps it,
    and holds Take over from the import in More; a retired list has no Save and no More. Delete and Take over
    are "are you sure" boxes that carry the list's version tag as it was read, each drawn disabled with the
    kit's sentence for a person who may not make its call, and each redraws the head and the form
    (ShowMailingList::PARTS), the page asking first where the form holds changes not saved. Every address of
    the page that comes back to it keeps where it was opened from ($kept).

    The part #mailingListDetails holds the form (#mailingListForm, PATCH to the page's own address, acting in
    place), with $etag, its refusal, and in a hidden field the fields as drawn ($drawn), so a form sent
    unchanged sends nothing. Its section, Mailing list, holds the list's fields (admin.mailingLists.fields):
    Name, Description, and for a subscribed list Open to the public, open where $fieldsOpen; then its type and,
    for a computed list, the people it follows ($people), which are fixed once the list is made and are text,
    with when it was made. After a refusal what was typed is put back and each field the API names is marked.

    After the form, the section Recipients (#mailingListRecipients) counts them and lists each address with its
    person, a link to the person's page, where it has one ($members, a page of listMailingListMembers or its
    refusal), paged in place (ShowMailingList::RECIPIENTS), keeping where the page was opened from. Where the
    person may not see who is on a list, the members are a record they are not shown: $members is null, and
    the card says so and draws no table.
--}}
@use('App\Http\Controllers\Admin\MailingLists\ChangeMailingList')
@use('App\Http\Controllers\Admin\MailingLists\ShowMailingList')
@use('App\Support\Admin\Lists\ListAddress')
@use('App\Support\Admin\MailingListWords')
@use('App\Support\Admin\RecordTags')
@php
    $form = ChangeMailingList::FORM;
    $tone = MailingListWords::tone($list);
@endphp
<x-layouts.admin :title="$list->name">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$list->name" :steps="$steps" part="mailingListHead" :tone="$tone" :form="$keptHere ? ShowMailingList::FORM_ID : null" :save-why-off="$saveWhyOff"
                   :sections="['mailingListSection' => 'Mailing list', 'recipientsSection' => 'Recipients']"
                   :discard="route('admin.mailingLists.show', ['mailingListId' => $list->id, ...$kept])" :redraw="ShowMailingList::PARTS" :changed="$faults->form === $form">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="mailingListStatus">{{ MailingListWords::status($list) }}</x-status>
        </x-slot:line>
        @if ($keptHere || $imported)
            <x-slot:actions>
                @if ($imported)
                    <x-permitted-action item operation="changeMailingList" label="Take over from the import" testid="takeOverMailingList">
                        <x-confirm-action item id="takeOverMailingList" testid="takeOverMailingList" label="Take over from the import" :title="'Take over '.$list->name.' from the import?'" confirm="Take over" tone="primary" :target="\App\Http\Controllers\Admin\MailingLists\ShowMailingList::PARTS"
                                          :action="route('admin.mailingLists.takeOver', ['mailingListId' => $list->id, ...$kept])" :etag="RecordTags::forForm(request(), null, $list->etag)">
                            <p class="mb-0">From then on the list is kept here, and the import no longer changes it.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @else
                    <x-permitted-action item operation="changeMailingList" label="Delete" testid="retireMailingList">
                        <x-confirm-action item id="retireMailingList" testid="retireMailingList" label="Delete" :title="'Delete '.$list->name.'?'" confirm="Delete" :target="\App\Http\Controllers\Admin\MailingLists\ShowMailingList::PARTS"
                                          :action="route('admin.mailingLists.retire', ['mailingListId' => $list->id, ...$kept])" :etag="RecordTags::forForm(request(), null, $list->etag)">
                            <p class="mb-0">Nothing more is sent to it. It stays in the list as retired.</p>
                        </x-confirm-action>
                    </x-permitted-action>
                @endif
            </x-slot:actions>
        @endif
    </x-record-head>
    <div class="mh-record">
        <div id="mailingListDetails" data-mh-part>
            <form id="{{ ShowMailingList::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.mailingLists.change', ['mailingListId' => $list->id, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\MailingLists\ShowMailingList::PARTS }}" data-testid="mailingListForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                <input type="hidden" name="{{ ChangeMailingList::DRAWN }}" value="{{ $drawn }}">
                @if ($faults->refusalFor($form) !== null)
                    <div class="mh-record__refusal" data-testid="mailingListRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
                @endif
                <x-record-section id="mailingListSection" title="Mailing list" card testid="sectionMailingList">
                    <fieldset @disabled(! $fieldsOpen) data-testid="mailingListFields">
                        @if ($imported)
                            <div class="form-hint mb-3" data-testid="mailingListImported">The import keeps this list. Nothing is sent to it until it is taken over.</div>
                        @elseif ($list->retiredAt !== null)
                            <div class="form-hint mb-3" data-testid="mailingListRetired">Retired <x-moment :at="$list->retiredAt" />. Nothing more is sent to it.</div>
                        @elseif ($saveWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="mailingListNoPermission">{{ $saveWhyOff }}</div>
                        @endif
                        @include('admin.mailingLists.fields', ['form' => $form, 'list' => $list, 'sets' => [], 'records' => []])
                    </fieldset>
                    <dl class="row mb-0" data-testid="mailingListFixed">
                        <dt class="col-5">Type</dt>
                        <dd class="col-7" data-testid="mailingListType">{{ MailingListWords::type($list->type ?? '') }}</dd>
                        @if ($people !== null)
                            <dt class="col-5">People</dt>
                            <dd class="col-7" data-testid="mailingListPeople">{{ $people }}</dd>
                        @endif
                        <dt class="col-5">Created</dt>
                        <dd class="col-7"><x-moment :at="$list->createdAt" /></dd>
                    </dl>
                    <div class="form-hint mt-2" data-testid="mailingListFixedLine">The type and the people are fixed once the list is made.</div>
                </x-record-section>
            </form>
        </div>

        <x-record-section id="recipientsSection" title="Recipients" testid="sectionRecipients">
            <x-card title="Everyone on the list now" id="mailingListRecipientsTitle" part="mailingListRecipients" flush testid="mailingListRecipients" :level="3">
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
                                            <x-person-link :id="$member->person->id" :name="$member->person->name" />
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    <x-admin.pager :target="ShowMailingList::RECIPIENTS" :list="$members" :cursor="$members->nextCursor" :filters="[ListAddress::FIELD]" label="Pages of the recipients" :footer="true" />
                @endif
            </x-card>
        </x-record-section>
    </div>
</x-layouts.admin>
