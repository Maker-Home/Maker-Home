{{--
    The card "Check-in tablets" on a class's page, the teaching card's and the admin's event page's
    (App\Services\Events\CheckInTabletsCard, docs/design.md HW-11), from $tablets: each tablet by its
    name, with its location and status where the server gave them, "Pointed here" and Release, behind
    the kit's "are you sure", on one pointed at this class, Point here on one available, and "In use" on
    one that is neither. "No check-in tablets are set up." where there is none. Where the person may not
    point a tablet at the class, one Point a tablet drawn disabled with the words why (<x-permitted-action>);
    another refusal of the list in the server's words. A press's refusal is drawn in its tablet's row, or
    at the top where that row is gone. It is drawn in the part #checkInTablets, always, which each press
    redraws, and holds nothing where $tablets is null.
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
                                <span class="badge bg-green-lt" data-testid="checkInTabletPointedHere">{{ TabletWords::POINTED_HERE }}</span>
                            @elseif (! $tablet['available'])
                                <span class="badge bg-secondary-lt" data-testid="checkInTabletInUse">{{ TabletWords::IN_USE }}</span>
                            @endif
                            <span class="ms-auto">
                                @if ($tablet['point'] !== null)
                                    <form method="post" action="{{ $tablet['point'] }}" data-mh-target="checkInTablets" data-testid="pointTabletForm">
                                        @csrf
                                        @method('PUT')
                                        <button type="submit" class="btn btn-sm btn-primary" data-testid="pointTablet">{{ TabletWords::POINT }}</button>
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
