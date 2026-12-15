{{--
    The page of classes (App\Http\Controllers\Portal\Classes\ShowClasses, EVT-17, POR-8): the catalog of the
    classes a person can come to, as the visitor's Classes page draws it, with the person's requests beside it.

    The head has one button, Interested in teaching, a plain link to the Teaching page (POR-12).

    Two columns (<x-split>). The main one is one part (ShowClasses::CATALOG), which a view, the search and a
    chip each redraw in place: the bar (public.classes.bar), Views, All classes or Coming up, and the search by
    name; then, where the programs could be read, the chips and the groups (public.classes.groups), A to Z and
    "Other classes" last, each program a card (portal.classes.card) in the kit's grid. Where none is listed, "No
    classes to show", and where the address narrows them to none, "No results." with Show all classes. A
    refusal of the programs ($programsRefused) is drawn in place of the groups, in the server's words.

    The side: "You're interested in" ($requests), each open request by its program's name or the name typed,
    with the days and times in one line, Message the steward on a suggestion that names an area
    ($request['message'], drawn disabled with its words where the area has no steward yet) and Not interested
    behind the kit's "are you sure", or "Nothing yet"; and "Suggest a class", with the soft button that opens
    its form ($suggest) in the modal. The side stands on top on a narrow screen. A refusal of the requests
    ($requestsRefused) is drawn in its place, and of Not interested in its card, in the server's words.

    Every press acts in place (public/assets/parts.js). Not interested, a program's page and Suggest a class,
    each opened in the modal, redraw the two lists, the parts ShowClasses::LISTS.
--}}
@use('App\Http\Controllers\Portal\Classes\ShowClasses')
@use('App\Http\Controllers\Portal\Classes\WithdrawSessionRequest')
<x-layouts.portal :title="ShowClasses::TITLE">
    <x-page-header :title="ShowClasses::TITLE">
        <x-slot:actions>
            <x-button :href="route('portal.teaching')" testid="interestedInTeaching">Interested in teaching</x-button>
        </x-slot:actions>
    </x-page-header>

    <x-split>
        <x-slot:side>
            <div class="d-grid gap-3">
                <x-card plain title="You're interested in" id="sessionRequestsTitle" part="sessionRequests" testid="sessionRequests">
                    @if ($faults->refusalFor(WithdrawSessionRequest::FORM) !== null)
                        <x-refusal :refusal="$faults->refusalFor(WithdrawSessionRequest::FORM)" />
                    @endif
                    @if ($requestsRefused !== null)
                        <x-refusal :refusal="$requestsRefused" />
                    @elseif ($requests === [])
                        <p class="mb-0" data-testid="noSessionRequests">Nothing yet</p>
                    @else
                        <ul class="list-unstyled d-grid gap-3 mb-0">
                            @foreach ($requests as $request)
                                <li data-testid="sessionRequest">
                                    <span class="d-block fw-bold">{{ $request['name'] }}</span>
                                    <span class="d-block text-secondary mb-2" data-testid="sessionRequestWhen">{{ $request['when'] }}</span>
                                    @if ($request['message'] !== null)
                                        <p class="mb-2">
                                            @if ($request['message']['disabled'] === null)
                                                <x-button small :href="$request['message']['href']" modal target="sessionRequests" testid="messageSteward">{{ $request['message']['words'] }}</x-button>
                                            @else
                                                <x-permitted-action :when="false" :label="$request['message']['words']" testid="messageSteward" :words="$request['message']['disabled']" small />
                                            @endif
                                        </p>
                                    @endif
                                    <x-confirm-action :id="'withdrawSessionRequest'.$loop->index" testid="withdrawSessionRequest" label="Not interested" :title="'Remove your interest in '.$request['name'].'?'" confirm="Remove"
                                                      method="delete" :action="$request['withdraw']" small :target="\App\Http\Controllers\Portal\Classes\ShowClasses::LISTS"
                                                      :etag="\App\Support\Admin\RecordTags::forForm(request(), WithdrawSessionRequest::FORM, $request['etag'])" />
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-card>
                <x-card plain title="Suggest a class" id="suggestClassTitle" testid="suggestClass">
                    <x-slot:actions>
                        <x-button variant="soft" :href="$suggest" modal :target="\App\Http\Controllers\Portal\Classes\ShowClasses::LISTS" testid="suggestClassOpen">Suggest a class</x-button>
                    </x-slot:actions>
                </x-card>
            </div>
        </x-slot:side>

        <div id="classPrograms" class="mh-classes" data-mh-part>
            @include('public.classes.bar', ['part' => ShowClasses::CATALOG])
            @if ($programsRefused !== null)
                <x-refusal :refusal="$programsRefused" />
            @else
                @include('public.classes.groups', ['part' => ShowClasses::CATALOG, 'cardView' => 'portal.classes.card', 'more' => false])
            @endif
        </div>
    </x-split>
</x-layouts.portal>
