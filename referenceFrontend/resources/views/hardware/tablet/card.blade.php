{{--
    The card Check-in tablets on a session's page, the teaching card's and the admin's, for an instructor or
    an admin: each tablet in $tablets by its name, with Release on one pointed here and Point here on one
    available, Point a tablet drawn disabled with the words why where the person may not point one, and a
    refusal in its tablet's row (HW-11). It is the part #checkInTablets, which each press redraws, and holds
    nothing where $tablets is null.
--}}
@use('App\Support\Hardware\TabletWords')
<div id="checkInTablets" data-mh-part>
@if ($tablets !== null)
    <section class="card mt-3" aria-labelledby="checkInTabletsTitle" data-testid="checkInTablets">
        <div class="card-header">
            <h2 class="card-title" id="checkInTabletsTitle">{{ TabletWords::CARD_TITLE }}</h2>
        </div>
        @if ($tablets['pointRefused'])
            <div class="card-body">
                <x-permitted-action operation="pointCheckInTablet" :when="false" :label="TabletWords::POINT_A_TABLET" testid="pointTablet" :words="TabletWords::CANT_POINT" />
            </div>
        @elseif ($tablets['refused'] !== null)
            <div class="card-body" data-testid="checkInTabletsRefused"><x-refusal :refusal="$tablets['refused']" /></div>
        @elseif ($tablets['tablets'] === [])
            <div class="card-body"><p class="text-secondary mb-0" data-testid="noCheckInTablets">{{ TabletWords::NONE }}</p></div>
        @else
            @if ($tablets['pressRefused'] !== null)
                <div class="card-body pb-0" data-testid="checkInTabletRefused"><x-refusal :refusal="$tablets['pressRefused']" /></div>
            @endif
            <div class="list-group list-group-flush">
                @foreach ($tablets['tablets'] as $tablet)
                    @php
                        $where = implode(' · ', array_filter([$tablet['location'], $tablet['status']], static fn (?string $words): bool => $words !== null && $words !== ''));
                    @endphp
                    <div class="list-group-item" id="checkInTablet-{{ $tablet['id'] }}" data-testid="checkInTablet">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="fw-medium" data-testid="checkInTabletName">{{ $tablet['name'] }}</span>
                            @if ($tablet['pointedHere'])
                                <x-status tone="success" data-testid="checkInTabletPointedHere">{{ TabletWords::POINTED_HERE }}</x-status>
                            @elseif (! $tablet['available'])
                                <x-status tone="neutral" data-testid="checkInTabletInUse">{{ TabletWords::IN_USE }}</x-status>
                            @endif
                            <span class="ms-auto">
                                @if ($tablet['point'] !== null)
                                    <form method="post" action="{{ $tablet['point'] }}" data-mh-target="checkInTablets" data-testid="pointTabletForm">
                                        @csrf
                                        @method('PUT')
                                        <x-button variant="primary" small testid="pointTablet">{{ TabletWords::POINT }}</x-button>
                                    </form>
                                @elseif ($tablet['release'] !== null)
                                    <x-confirm-action :id="'releaseTablet-'.$tablet['id']" testid="releaseTablet" :label="TabletWords::RELEASE" :title="TabletWords::RELEASE_TITLE" :confirm="TabletWords::RELEASE"
                                                      method="delete" small :action="$tablet['release']" target="checkInTablets">
                                        <p class="mb-0">{{ TabletWords::RELEASE_WORDS }}</p>
                                    </x-confirm-action>
                                @endif
                            </span>
                        </div>
                        @if ($where !== '')
                            <p class="text-secondary small mb-0 mt-1" data-testid="checkInTabletWhere">{{ $where }}</p>
                        @endif
                        @if ($tablet['refusal'] !== null)
                            <div class="mt-2" data-testid="checkInTabletRefused"><x-refusal :refusal="$tablet['refusal']" /></div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </section>
@endif
</div>
