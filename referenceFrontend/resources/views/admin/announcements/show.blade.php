{{--
    One announcement, a page that is its form under its head, with Delete in More and the section Where it went
    (MSG-12, ADM-1). $steps is the way back and the stepping, $saveWhyOff why Save is drawn disabled,
    $ended whether it has no Save and no More, $etag its version tag, $drawn the fields as drawn, so a form sent
    unchanged sends nothing, $startsAt and $endsAt its moments, $startEditable whether Starts is still open,
    $fieldsOpen whether the fields are open at all, $broadcast the broadcast that sent it or $broadcastRefused
    the server's words, and $kept the page it was opened from, which every address of the page keeps and the
    form carries among its fields. Save and Discard redraw the head and the form in place, Delete redraws them
    and Where it went, and the page asks first where the form holds changes not saved.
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
