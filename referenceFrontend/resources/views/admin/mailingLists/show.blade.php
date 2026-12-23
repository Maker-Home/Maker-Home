{{--
    One mailing list, a page that is its form under its head, with Delete or Take over from the import in More
    and the section Recipients after the form (MSG-3, MSG-4, MIG-25, ADM-1). $steps is the way back and
    the stepping; $saveWhyOff why Save is drawn disabled; $keptHere whether the list is kept here, when it has
    Save and Delete; $imported whether the import keeps it, when it has no Save, its fields drawn disabled under
    the line that says so, and Take over from the import; a retired list has neither; $etag its version tag;
    $drawn the fields as drawn, so a form sent unchanged sends nothing; $fieldsOpen whether the fields are open;
    $people the people a computed list follows, text since they are fixed once the list is made; $members a page
    of the recipients, each address with its person, or its refusal, or null where the person may not see who is
    on a list, when the card says so; and $kept the page it was opened from, which every address of the page
    keeps. Delete and Take over carry the version tag, are drawn disabled with the kit's sentence for a person
    who may not make the call, and redraw the head and the form, the page asking first where the form holds
    changes not saved. After a refusal what was typed is put back and each field the API names is marked.
--}}
@use('App\Http\Controllers\Admin\MailingLists\ChangeMailingList')
@use('App\Http\Controllers\Admin\MailingLists\ShowMailingList')
@use('App\Support\Admin\Lists\ListUrl')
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
                                            <x-person-link :person="$member->person" />
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    <x-pager :target="ShowMailingList::RECIPIENTS" :list="$members" :cursor="$members->nextCursor" :filters="[ListUrl::FIELD]" label="Pages of the recipients" :footer="true" />
                @endif
            </x-card>
        </x-record-section>
    </div>
</x-layouts.admin>
