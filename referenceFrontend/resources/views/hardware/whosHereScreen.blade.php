{{--
    The who's-here screen (App\Http\Controllers\Hardware\WhosHereScreen, docs/design.md HW-10, SEC-67):
    a screen of its own on the page shell as a kiosk, with no menu and nothing a touch could follow. The
    heading, then how many are in the building, by the rows the server answered, and every name in a grid
    of large type, in the server's order; nothing else of a person. $names is the names, or null where the
    read was refused, with $refusal then, drawn in the server's words where the names would stand. $more
    says pages of the roster were left unread. $siteName is the organization's name, read as the hardware.

    The line under the roster is two parts side by side: the words ($status, presenceStatus), which read
    the page again every $readAgain seconds and name the roster and the time as the parts their answer
    redraws, and the time of the last read answered ($time, presenceTime, empty where none was). Where
    $drawsAll is false (a read again that failed while the names are recent) neither the roster nor the
    time is drawn as a part, so that read redraws the words alone and the names and their time stay.

    The roster and the words each declare that what they show stays good for STALE_SECONDS without a
    read answered (data-mh-good-for). Past that, answered or not, public/assets/parts.js draws each with
    its template beside it: the roster with no names, and the words saying it was not updated since the
    time that stays.
--}}
@use('App\Http\Controllers\Hardware\WhosHereScreen')
@use('App\Support\Hardware\PresenceWords')
<x-layouts.page :title="PresenceWords::TITLE" :site-name="$siteName" kiosk>
    <div class="py-3" data-testid="whosHere">
        <h1 class="display-5 mb-3">{{ PresenceWords::TITLE }}</h1>
        @if ($drawsAll)
            <div id="{{ WhosHereScreen::ROSTER }}" data-mh-part data-mh-good-for="{{ WhosHereScreen::STALE_SECONDS }}" data-testid="presenceRoster">
                @if ($names === null)
                    <div data-testid="presenceRefused"><x-refusal :refusal="$refusal" /></div>
                @elseif ($names === [])
                    <p class="display-6 mb-0" data-testid="presenceNobody">{{ PresenceWords::NOBODY }}</p>
                @else
                    <p class="h2 text-secondary mb-3" data-testid="presenceCount">{{ PresenceWords::inTheBuilding(count($names)) }}</p>
                    <ul class="row g-3 list-unstyled mb-0" data-testid="presenceNames">
                        @foreach ($names as $name)
                            <li class="col-12 col-sm-6 col-lg-4 col-xxl-3 display-6" data-testid="presenceName">{{ $name }}</li>
                        @endforeach
                    </ul>
                    @if ($more)
                        <p class="mt-3 mb-0" data-testid="presenceMore">{{ PresenceWords::MORE }}</p>
                    @endif
                @endif
            </div>
        @else
            <div data-testid="presenceRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        <p class="text-secondary mt-4 mb-0" data-testid="presenceUpdated">
            <span id="{{ WhosHereScreen::STATUS }}" data-mh-part data-mh-good-for="{{ WhosHereScreen::STALE_SECONDS }}" data-mh-read-again="{{ $readAgain }}" data-mh-target="{{ WhosHereScreen::ROSTER }} {{ WhosHereScreen::TIME }}">{{ $status }}</span>
            @if ($drawsAll)
                <span id="{{ WhosHereScreen::TIME }}" data-mh-part>{{ $time }}</span>
            @endif
        </p>
        <template data-mh-stale-for="{{ WhosHereScreen::ROSTER }}"><p class="display-6 mb-0" data-testid="presenceStale">{{ PresenceWords::STALE }}</p></template>
        <template data-mh-stale-for="{{ WhosHereScreen::STATUS }}">{{ PresenceWords::updated(false, true) }}</template>
    </div>
</x-layouts.page>
