{{--
    The Offers tab of Class demand (App\Http\Controllers\Admin\ClassDemand\ShowOffers, EVT-18): the offers
    to teach ($listed, paged by the API's cursor), under the list's bar (<x-list-bar>, $bar: Views with Open,
    Course, Class, Status, Apply and Clear all, App\Http\Controllers\Admin\ClassDemand\OffersList), which with
    the pager redraws the bar and the list in place ($kept, the list's filters), each row its own anchor (`offer-` and its id). Its course, or its class with the class's first start;
    the instructor as the server names them, leading to their page where $personLinks has its address, or
    nothing; for an offer for a course, the starts offered;
    the note; and when it was offered. A course's or a class's name leads to its page where $courseLinks or
    $classLinks has its address (ClassDemandLinks), and is plain words where not. Accept: for a class's offer behind the confirm box, for a course's
    a link to its form (admin.classDemand.offers.accept), opened in a modal. Decline asks the reason
    behind the confirm box. Each form sends its row's key ($keys). Both are drawn disabled for a person
    who may not make its call (acceptTeachingOffer, declineTeachingOffer), and only an open offer has them:
    one decided says its status in their place. The list is the part #offersList: Decline, and the save of a
    course's Accept, redraw it in place, with a refusal at its top; a class's Accept leads to the class's
    page, so it is a page of its own.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin title="Class demand">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    @include('admin.classDemand.head')

    <x-tab-panel>
        @include('admin.shared.done')
        <x-list-bar :bar="$bar" label="Offers" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Offers" id="offersTitle" part="offersList" flush testid="offers">
                @include('admin.classDemand.rowRefusal')
                @if ($listed->items === [])
                    <x-empty icon="inbox" testid="noOffers">{{ $filtered ? 'No offer is in this list.' : 'No offers yet.' }}</x-empty>
                @else
                    <x-table label="Offers to teach" :headings="['Course or class', 'Instructor', 'Dates offered', 'Note', 'Offered', 'Actions']" actions>
                        @foreach ($listed->items as $offer)
                            @php($forClass = $offer->event !== null && $offer->starts === [])
                            <tr id="offer-{{ $offer->id }}" data-testid="offerRow">
                                <td>
                                    @if ($forClass)
                                        @if (isset($classLinks[$offer->event->id]))
                                            <a href="{{ $classLinks[$offer->event->id] }}">{{ $offer->event->title }}</a>,
                                        @else
                                            {{ $offer->event->title }},
                                        @endif
                                        <x-moment :at="$offer->event->startsAt" />
                                    @elseif (isset($courseLinks[$offer->course->id]))
                                        <a href="{{ $courseLinks[$offer->course->id] }}">{{ $offer->course->name }}</a>
                                    @else
                                        {{ $offer->course->name }}
                                    @endif
                                </td>
                                <td>
                                    @if ($offer->person !== null && isset($personLinks[$offer->person->id]))
                                        <a href="{{ $personLinks[$offer->person->id] }}">{{ $offer->person->name }}</a>
                                    @else
                                        {{ $offer->person?->name }}
                                    @endif
                                </td>
                                <td data-testid="offerStarts">
                                    @foreach ($offer->starts as $start)
                                        <div><x-moment :at="$start" /></div>
                                    @endforeach
                                </td>
                                <td>{{ $offer->note }}</td>
                                <td><x-moment :at="$offer->createdAt" /></td>
                                <td>
                                    @if ($offer->status->value === 'open')
                                        <div class="btn-list flex-nowrap">
                                            <x-permitted-action operation="acceptTeachingOffer" label="Accept" testid="accept" small>
                                                @if ($forClass)
                                                    <x-confirm-action :id="'accept-'.$offer->id" testid="accept" label="Accept" small tone="primary" title="Accept this offer?" confirm="Accept"
                                                                      :action="route('admin.classDemand.offers.acceptance', ['teachingOfferId' => $offer->id])" page :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\ClassDemand\AcceptOffer::form($offer->id), $offer->etag)">
                                                        <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys[$offer->id]['accept'] }}"></x-slot:fields>
                                                        <p class="mb-0">{{ $offer->person?->name ?? 'The instructor' }} is added as an instructor of {{ $offer->event->title }}.</p>
                                                    </x-confirm-action>
                                                @else
                                                    <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.classDemand.offers.accept', ['teachingOfferId' => $offer->id]) }}" data-mh-modal data-mh-target="offersList" data-testid="accept">Accept</a>
                                                @endif
                                            </x-permitted-action>
                                            <x-permitted-action operation="declineTeachingOffer" label="Decline" testid="decline" small>
                                                <x-confirm-action :id="'decline-'.$offer->id" testid="decline" label="Decline" small title="Decline this offer?" confirm="Decline"
                                                                  :action="route('admin.classDemand.offers.decline', ['teachingOfferId' => $offer->id])" target="offersList" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\ClassDemand\DeclineOffer::form($offer->id), $offer->etag)">
                                                    <x-slot:fields><input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $keys[$offer->id]['decline'] }}"></x-slot:fields>
                                                    <div class="mb-0">
                                                        <label class="form-label required" for="decline-{{ $offer->id }}-reason">Reason</label>
                                                        <textarea class="form-control" id="decline-{{ $offer->id }}-reason" name="reason" rows="3" required></textarea>
                                                    </div>
                                                </x-confirm-action>
                                            </x-permitted-action>
                                        </div>
                                    @else
                                        <span class="text-secondary" data-testid="rowStatus">{{ \App\Support\Admin\Words::of($offer->status) }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$listed" :cursor="$listed->nextCursor" :filters="array_keys($kept)" label="Pages of the offers" footer />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
