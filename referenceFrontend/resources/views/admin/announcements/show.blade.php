{{--
    One announcement (App\Http\Controllers\Admin\Announcements\ShowAnnouncement, MSG-12). The head names it
    with its status. The main column shows its text, drawn with its marks as a document's text is drawn
    (<x-version-body>, $text), so nothing in it runs or loads from elsewhere, with when and by whom it was
    posted. The side column shows Where it went: Starts, Ends and Website; where it was sent ($broadcast, the
    broadcast that sent it, or $broadcastRefused, the server's words where it could not be read), each channel with
    its figures as the server gives them and each shared place with its state, and a link to the broadcast's
    page; then each persistent place with where it stands there. While the broadcast is not done, or a
    persistent place waits for the next run ($readAgain), Where it went reads itself again every
    ShowAnnouncement::READ_AGAIN_SECONDS seconds. Then the actions of one not ended ($current): Edit, which
    opens its form in a modal, and Retire, behind a confirm; each drawn disabled where the person may not
    post announcements ($mayPost). An ended one draws both disabled, saying it has ended, and says when it
    was retired, or else when it ended. Each press acts in place, redrawing ShowAnnouncement::CHANGE, and a
    refusal of Retire stands beside it.
--}}
@use('App\Http\Controllers\Admin\Announcements\AnnouncementWords')
@use('App\Http\Controllers\Admin\Announcements\RetireAnnouncement')
@use('App\Http\Controllers\Admin\Announcements\ShowAnnouncement')
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastWords')
@php
    $count = static fn (?int $figure): string => $figure === null ? '—' : number_format($figure);
@endphp
<x-layouts.admin :title="$announcement->title">
    <div id="announcementHead" data-mh-part>
        <x-page-header :title="$announcement->title" :back="route('admin.announcements.index')" back-label="Announcements">
            <span class="{{ AnnouncementWords::badge($announcement->status) }}" data-testid="status">{{ AnnouncementWords::status($announcement->status) }}</span>
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <x-split>
        <x-slot:side>
            <div id="announcementWhere" data-mh-part @if ($readAgain) data-mh-read-again="{{ ShowAnnouncement::READ_AGAIN_SECONDS }}" @endif data-testid="wherePart">
                <x-card title="Where it went" id="whereTitle" testid="where">
                    <dl class="row mb-0">
                        <dt class="col-6">Starts</dt>
                        <dd class="col-6" data-testid="whereStarts"><x-moment :at="$announcement->startsAt" /></dd>
                        <dt class="col-6">Ends</dt>
                        <dd class="col-6" data-testid="whereEnds"><x-moment :at="$announcement->endsAt" /></dd>
                        <dt class="col-6">Website</dt>
                        <dd class="col-6" data-testid="whereWebsite">{{ AnnouncementWords::website($announcement->websiteVisibility) }}</dd>
                        @if ($broadcast !== null)
                            @foreach ($broadcast->results as $row)
                                <dt class="col-6">{{ BroadcastWords::channel($row->channel) }}</dt>
                                <dd class="col-6" data-testid="whereChannel">{{ $count($row->sent) }} of {{ $count($row->recipients) }} sent{{ $row->failed > 0 ? ', '.$count($row->failed).' failed' : '' }}</dd>
                            @endforeach
                            @foreach ($broadcast->sharedPlaces ?? [] as $place)
                                <dt class="col-6">{{ $place->name ?? $place->place }}</dt>
                                <dd class="col-6"><span class="{{ BroadcastWords::placeBadge($place->state) }}" data-testid="wherePlace">{{ BroadcastWords::placeState($place->state) }}</span></dd>
                            @endforeach
                        @endif
                        @foreach ($announcement->persistentPlaces ?? [] as $persistent)
                            <dt class="col-6">{{ $persistent->name }} description</dt>
                            <dd class="col-6"><span class="{{ AnnouncementWords::persistentPlaceBadge($persistent) }}" data-testid="wherePersistent">{{ AnnouncementWords::persistentPlaceState($persistent) }}</span></dd>
                        @endforeach
                    </dl>
                    @if ($broadcast !== null)
                        <p class="mt-3 mb-0" data-testid="whereBroadcast">{{ BroadcastWords::status($broadcast->status) }}. <a href="{{ route('admin.broadcasts.show', ['broadcastId' => $broadcast->id]) }}">Open the broadcast</a></p>
                    @elseif ($broadcastRefused !== null)
                        <div class="mt-3"><x-refusal :refusal="$broadcastRefused" /></div>
                    @endif
                </x-card>
            </div>

            <section class="card mt-3" id="announcementActions" data-mh-part aria-labelledby="announcementActionsTitle" data-testid="actions">
                <div class="card-header"><h2 class="card-title" id="announcementActionsTitle">{{ AnnouncementWords::status($announcement->status) }}</h2></div>
                <div class="card-body">
                    @if ($current)
                        <div class="btn-list">
                            <x-permitted-action :when="$mayPost" label="Edit" testid="editAnnouncement">
                                <a class="btn btn-primary" href="{{ route('admin.announcements.edit', ['announcementId' => $announcement->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Announcements\ShowAnnouncement::CHANGE }}" data-testid="editAnnouncement">Edit</a>
                            </x-permitted-action>
                            <x-permitted-action :when="$mayPost" label="Retire" testid="retireAnnouncement">
                                <x-confirm-action id="retireAnnouncement" testid="retireAnnouncement" label="Retire" :title="'Retire '.$announcement->title.'?'" confirm="Retire it" method="delete"
                                                  :target="\App\Http\Controllers\Admin\Announcements\ShowAnnouncement::CHANGE" :action="route('admin.announcements.retire', ['announcementId' => $announcement->id])"
                                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), RetireAnnouncement::FORM, $announcement->etag)">
                                    <p class="mb-0">{{ AnnouncementWords::RETIRE }}</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </div>
                        @include('admin.shared.formRefusal', ['form' => RetireAnnouncement::FORM])
                    @else
                        <div class="btn-list mb-3">
                            <x-permitted-action :when="false" label="Edit" testid="editAnnouncement" :words="AnnouncementWords::ENDED" />
                            <x-permitted-action :when="false" label="Retire" testid="retireAnnouncement" :words="AnnouncementWords::ENDED" />
                        </div>
                        @if ($announcement->retiredAt !== null)
                            <p class="mb-0" data-testid="retiredAt">Retired <x-moment :at="$announcement->retiredAt" />.</p>
                        @else
                            <p class="mb-0" data-testid="endedAt">Ended <x-moment :at="$announcement->endsAt" />.</p>
                        @endif
                    @endif
                </div>
            </section>
        </x-slot:side>

        <x-card :title="$announcement->title" id="announcementTextTitle" part="announcementText" testid="text">
            <div data-testid="announcementBody">
                <x-version-body :body="$text" :level="2" />
            </div>
            <p class="text-secondary mt-3 mb-0" data-testid="posted">Posted <x-moment :at="$announcement->postedAt" />@if (AnnouncementWords::postedBy($announcement) !== null) by {{ AnnouncementWords::postedBy($announcement) }}@endif</p>
        </x-card>
    </x-split>
</x-layouts.admin>
