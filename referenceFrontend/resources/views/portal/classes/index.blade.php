{{--
    The page of classes (App\Http\Controllers\Portal\Classes\ShowClasses, EVT-17), in two columns
    (<x-split>). The main one: a card for each course ($cards, App\Support\Portal\CourseCard), each one link
    to the course's page, opened in the modal. On the left the mark, the name and who can come as small
    plain marks; on the right the one line with its dot and the one button, which is part of the link, so
    the card has one place to press. With none, "No classes to show". The kit's event card
    (<x-calendar.event>) is not used: it draws a line of when and where from a start and an end, which a
    course does not have, so the card is drawn with the kit's plain parts.

    The side: "You're interested in" ($requests), each open request by its course's name or the name
    typed, with the days and times in one line and Not interested behind the kit's "are you sure", or
    "Nothing yet"; and
    "Suggest a class", with the soft button that opens its form ($suggest) in the modal. A refusal of a
    list ($coursesRefused, $requestsRefused) is drawn in its place, and of Not interested in its card, in
    the server's words. What the last form did is drawn at the top.

    Every press acts in place (public/assets/parts.js): Not interested, a course's page and Suggest a
    class, each opened in the modal, redraw the two lists, the parts ShowClasses::LISTS.
--}}
@use('App\Http\Controllers\Portal\Classes\ShowClasses')
@use('App\Http\Controllers\Portal\Classes\WithdrawClassRequest')
<x-layouts.portal :title="ShowClasses::TITLE">
    <x-page-header :title="ShowClasses::TITLE" />
    @include('admin.shared.done')

    <x-split>
        <x-slot:side>
            <div class="d-grid gap-3">
                <x-card plain title="You're interested in" id="classRequestsTitle" part="classRequests" testid="classRequests">
                    @if ($faults->refusalFor(WithdrawClassRequest::FORM) !== null)
                        <x-refusal :refusal="$faults->refusalFor(WithdrawClassRequest::FORM)" />
                    @endif
                    @if ($requestsRefused !== null)
                        <x-refusal :refusal="$requestsRefused" />
                    @elseif ($requests === [])
                        <p class="mb-0" data-testid="noClassRequests">Nothing yet</p>
                    @else
                        <ul class="list-unstyled d-grid gap-3 mb-0">
                            @foreach ($requests as $request)
                                <li data-testid="classRequest">
                                    <span class="d-block fw-bold">{{ $request['name'] }}</span>
                                    <span class="d-block text-secondary mb-2" data-testid="classRequestWhen">{{ $request['when'] }}</span>
                                    <x-confirm-action :id="'withdrawClassRequest'.$loop->index" testid="withdrawClassRequest" label="Not interested" :title="'Remove your interest in '.$request['name'].'?'" confirm="Remove"
                                                      method="delete" :action="$request['withdraw']" small :target="\App\Http\Controllers\Portal\Classes\ShowClasses::LISTS"
                                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), WithdrawClassRequest::FORM, $request['etag'])" />
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-card>
                <x-card plain title="Suggest a class" id="suggestClassTitle" testid="suggestClass">
                    <x-slot:actions>
                        <a class="btn mh-btn--soft" href="{{ $suggest }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::LISTS }}" data-testid="suggestClassOpen">Suggest a class</a>
                    </x-slot:actions>
                </x-card>
            </div>
        </x-slot:side>

        <div id="classCourses" data-mh-part>
        @if ($coursesRefused !== null)
            <x-refusal :refusal="$coursesRefused" />
        @elseif ($cards === [])
            <x-empty icon="calendar-event" testid="noCourses">No classes to show</x-empty>
        @else
            <ul class="list-unstyled d-grid gap-3 mb-0" aria-label="{{ ShowClasses::TITLE }}">
                @foreach ($cards as $card)
                    <li>
                        <a class="card card-link text-reset text-decoration-none" href="{{ $card->href }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::LISTS }}" data-testid="course">
                            <span class="card-body d-flex flex-wrap justify-content-between align-items-start gap-3">
                                <span class="d-flex flex-column align-items-start gap-1">
                                    <span class="{{ \App\Enums\CalendarTone::Teaching->classes() }}">{{ $card->mark }}</span>
                                    <span class="fw-bold" data-testid="courseName">{{ $card->name }}</span>
                                    @if ($card->who !== [])
                                        <span class="d-flex flex-wrap gap-1">
                                            @foreach ($card->who as $who)
                                                <span class="{{ \App\Enums\CalendarTone::Plain->classes() }}">{{ $who }}</span>
                                            @endforeach
                                        </span>
                                    @endif
                                </span>
                                <span class="d-flex flex-column align-items-end gap-2">
                                    <span class="{{ $card->dot->classes() }}" data-testid="courseLine">{{ $card->line }}</span>
                                    <span @class(['btn', 'btn-sm', 'btn-primary' => $card->actionLeads, 'btn-outline-secondary' => ! $card->actionLeads])>{{ $card->action }}</span>
                                </span>
                            </span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
        </div>
    </x-split>
</x-layouts.portal>
