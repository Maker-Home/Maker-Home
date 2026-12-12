{{--
    One announcement, a page that is its form (App\Http\Controllers\Admin\Announcements\ShowAnnouncement, MSG-12,
    ADM-1, D317). Under its head (<x-record-head>, the part #announcementHead), which stays in view: the way back
    and stepping ($steps), its title, and in the head's line its status in its tone and when and by whom it was
    posted; Save, which sends the form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where
    the person may not change announcements; and More, for one not $ended, which holds Delete, an "are you sure"
    box that carries the announcement's version tag as it was read, drawn disabled with the kit's sentence for a
    person who may not make its call (retireAnnouncement). An ended one has no Save and no More. Save and
    Discard redraw the head and the form (ShowAnnouncement::SAVE); Delete redraws them and Where it went
    (ShowAnnouncement::WHOLE), the page asking first where the form holds changes not saved. A refusal of
    Delete is said as the page's notice. Every address of the page that comes back to it keeps where it was
    opened from ($kept), and the form carries it among its fields too, so the form sent again after the dialog
    that confirms it is the person keeps it.

    The part #announcementDetails holds the form (#announcementForm, PATCH to the page's own address, acting in
    destination), with $etag, its refusal, and in hidden fields the fields as drawn ($drawn), so a form sent unchanged
    sends nothing, and the moment each moment's field showed. Its one section, Announcement: Title; Body, with
    the marks it may use; Starts ($startsAt), open while it is scheduled ($startEditable) and drawn disabled once
    it has started; Ends ($endsAt); and Website. Where $fieldsOpen is false the fields are drawn disabled with one
    line: when it ended or was retired, or the kit's sentence. Over the open fields of one that has started, one
    line says what Save does to it: the homes show the change, and what was sent stays sent. After a refusal what was typed is put back and
    each field the API names is marked.

    After the form, the part #announcementWhere, the section Where it went: where it was sent ($broadcast, the
    broadcast that sent it, or $broadcastRefused, the server's words where it could not be read), each channel
    with its figures as the server gives them and each destination with its state, and a link to the
    broadcast's page; then each pinned destination with where it stands there, as they stood when the page was
    loaded.
--}}
@use('App\ApiClient\AnnouncementWebsiteVisibility')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementInput')
@use('App\Http\Controllers\Admin\Announcements\AnnouncementWords')
@use('App\Http\Controllers\Admin\Announcements\ChangeAnnouncement')
@use('App\Http\Controllers\Admin\Announcements\RetireAnnouncement')
@use('App\Http\Controllers\Admin\Announcements\ShowAnnouncement')
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastWords')
@use('App\Support\Admin\RecordTags')
@php
    $form = ChangeAnnouncement::FORM;
    $title = $announcement->title;
    $tone = AnnouncementWords::tone($announcement->status);
    $chosen = $announcement->websiteVisibility instanceof AnnouncementWebsiteVisibility ? $announcement->websiteVisibility->value : $announcement->websiteVisibility;
    $website = $faults->form === $form ? old(AnnouncementInput::WEBSITE, $chosen) : $chosen;
    $postedBy = AnnouncementWords::postedBy($announcement);
    $count = static fn (?int $figure): string => $figure === null ? '—' : \App\Support\Admin\SystemWords::number($figure);
    $persistent = $announcement->pinnedDestinations ?? [];
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="announcementHead" :tone="$tone" :form="$ended ? null : ShowAnnouncement::FORM_ID" :save-why-off="$saveWhyOff"
                   :sections="['announcementSection' => 'Announcement', 'whereSection' => 'Where it went']"
                   :discard="route('admin.announcements.show', ['announcementId' => $announcement->id, ...$kept])" :redraw="ShowAnnouncement::SAVE" :changed="$faults->form === $form">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="status">{{ AnnouncementWords::status($announcement->status) }}</x-status>
            <span data-testid="posted">Posted <x-moment :at="$announcement->postedAt" />@if ($postedBy !== null) by {{ $postedBy }}@endif</span>
        </x-slot:line>
        @if (! $ended)
            <x-slot:actions>
                <x-permitted-action item operation="retireAnnouncement" label="Delete" testid="retireAnnouncement">
                    <x-confirm-action item id="retireAnnouncement" testid="retireAnnouncement" label="Delete" :title="'Delete '.$announcement->title.'?'" confirm="Delete" method="delete"
                                      :action="route('admin.announcements.retire', ['announcementId' => $announcement->id, ...$kept])" :target="\App\Http\Controllers\Admin\Announcements\ShowAnnouncement::WHOLE"
                                      :etag="RecordTags::forForm(request(), RetireAnnouncement::FORM, $announcement->etag)">
                        <p class="mb-0">{{ AnnouncementWords::RETIRE }}</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
    </x-record-head>
    <div class="mh-record">
        @include('admin.shared.formRefusal', ['form' => RetireAnnouncement::FORM, 'asNotice' => true])
        <div id="announcementDetails" data-mh-part>
            <form id="{{ ShowAnnouncement::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.announcements.change', ['announcementId' => $announcement->id, ...$kept]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Announcements\ShowAnnouncement::SAVE }}" data-testid="announcementForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                <input type="hidden" name="{{ ChangeAnnouncement::DRAWN }}" value="{{ $drawn }}">
                @foreach ($kept as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                <input type="hidden" name="{{ AnnouncementInput::STARTS.ChangeAnnouncement::SHOWN }}" value="{{ $announcement->startsAt->format(DATE_ATOM) }}">
                <input type="hidden" name="{{ AnnouncementInput::ENDS.ChangeAnnouncement::SHOWN }}" value="{{ $announcement->endsAt->format(DATE_ATOM) }}">
                @if ($faults->refusalFor($form) !== null)
                    <div class="mh-record__refusal" data-testid="announcementRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
                @endif
                <x-record-section id="announcementSection" title="Announcement" card testid="sectionAnnouncement">
                    <fieldset @disabled(! $fieldsOpen) data-testid="announcementFields">
                        @if ($announcement->retiredAt !== null)
                            <div class="form-hint mb-3" data-testid="retiredAt">Retired <x-moment :at="$announcement->retiredAt" />.</div>
                        @elseif ($ended)
                            <div class="form-hint mb-3" data-testid="endedAt">Ended <x-moment :at="$announcement->endsAt" />.</div>
                        @elseif ($saveWhyOff !== null)
                            <div class="form-hint mb-3" data-testid="announcementNoPermission">{{ $saveWhyOff }}</div>
                        @elseif (! $startEditable)
                            <div class="form-hint mb-3" data-testid="announcementSaveLine">The homes show the change. What was sent stays sent.</div>
                        @endif
                        <x-field :form="$form" :faults="$faults" field="title" label="Title" width="long" :value="$announcement->title" :required="$fieldsOpen" autocomplete="off" maxlength="200" testid="announcementTitle" />
                        <x-field :form="$form" :faults="$faults" field="body" label="Body" type="textarea" :value="$announcement->body" :required="$fieldsOpen" hint="Plain text with the marks below. Everything else shows exactly as typed, a tag or a script included." rows="8" testid="announcementBody" />
                        @include('admin.announcements.marks')
                        <x-field-row>
                            <x-field :form="$form" :faults="$faults" :field="AnnouncementInput::STARTS" :name="AnnouncementInput::STARTS" label="Starts" type="datetime-local" width="medium" :value="$startsAt" :hint="$startEditable || $ended ? null : 'It has started.'" testid="announcementStarts" :disabled="! $startEditable" />
                            <x-field :form="$form" :faults="$faults" :field="AnnouncementInput::ENDS" :name="AnnouncementInput::ENDS" label="Ends" type="datetime-local" width="medium" :value="$endsAt" :required="$fieldsOpen" testid="announcementEnds" />
                        </x-field-row>
                        <x-choices data-testid="website" :name="AnnouncementInput::WEBSITE" id="announcementWebsite" label="Website" :choices="AnnouncementWords::WEBSITE" :value="$website" testid="website" stacked :hide-label="false" />
                    </fieldset>
                </x-record-section>
            </form>
        </div>

        <div id="announcementWhere" data-mh-part data-testid="wherePart">
            <x-record-section id="whereSection" title="Where it went" card testid="where">
                @if ($broadcast === null && $broadcastRefused === null && $persistent === [])
                    <p class="mb-0" data-testid="whereNowhere">{{ $announcement->broadcastId === null ? 'It was sent nowhere. It is shown on the homes.' : 'It was sent. You can\'t see where.' }}</p>
                @else
                    @if ($broadcast !== null || $persistent !== [])
                        <dl class="row mb-0">
                            @if ($broadcast !== null)
                                @foreach ($broadcast->results as $row)
                                    <dt class="col-6">{{ BroadcastWords::channel($row->channel) }}</dt>
                                    <dd class="col-6" data-testid="whereChannel">{{ $count($row->sent) }} of {{ $count($row->recipients) }} sent{{ $row->failed > 0 ? ', '.$count($row->failed).' failed' : '' }}</dd>
                                @endforeach
                                @foreach ($broadcast->destinations ?? [] as $destination)
                                    <dt class="col-6">{{ $destination->name ?? $destination->destination }}</dt>
                                    <dd class="col-6"><x-status :tone="BroadcastWords::destinationTone($destination->state)" data-testid="wherePlace">{{ BroadcastWords::destinationState($destination->state) }}</x-status></dd>
                                @endforeach
                            @endif
                            @foreach ($persistent as $destination)
                                <dt class="col-6">{{ $destination->name }} description</dt>
                                <dd class="col-6"><x-status :tone="AnnouncementWords::pinTone($destination)" data-testid="wherePinned">{{ AnnouncementWords::pinState($destination) }}</x-status></dd>
                            @endforeach
                        </dl>
                    @endif
                    @if ($broadcast !== null)
                        <p class="mt-3 mb-0" data-testid="whereBroadcast">{{ BroadcastWords::status($broadcast->status) }}. <a href="{{ route('admin.broadcasts.show', ['broadcastId' => $broadcast->id]) }}">Open the broadcast</a></p>
                    @elseif ($broadcastRefused !== null)
                        <div class="mt-3"><x-refusal :refusal="$broadcastRefused" /></div>
                    @endif
                @endif
            </x-record-section>
        </div>
    </div>
</x-layouts.admin>
