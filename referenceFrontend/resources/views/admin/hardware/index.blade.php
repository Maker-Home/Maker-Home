{{--
    The Hardware page (App\Http\Controllers\Admin\Hardware\ListHardware): everything the organization has
    attached or placed, by name, each with its kind and where it is in words; its heartbeat, from whether
    it is set up and when it was last heard, marked Overdue where it has gone quiet ($now is the moment
    seen from); what the program in it says it is; what it shows; and the demonstration it is in, with its
    title where the reference reader knows the name and when it ends, and a sentence that it lets nobody
    in until it ends.

    Where $mayManage says the API lets the person manage hardware, Add hardware leads, and each piece that
    is not retired offers to change what it shows and to start or end a demonstration, each a form that
    opens in a modal, and Cut off and Retire, each an "are you sure" box. Set up is offered only where the
    server takes it, for a piece not set up or cut off; a piece that works says in one sentence that it is
    cut off first to be set up again. Moving a piece is not built yet, and the page says so in one
    sentence. The card is marked to be read again every $readAgain seconds (readAgain.js); with script off
    a person reads the page again. $more says pieces were left unread. On a phone the table's rows stack.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\ApiClient\HardwareState')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\ReaderDemonstrations')
<x-layouts.admin title="Hardware">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/readAgain.js?v={{ (int) filemtime(public_path('assets/readAgain.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Hardware">
        Everything attached or placed here: readers, tablets, stations and screens.
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.hardware.new') }}" data-mh-modal data-testid="addHardware">Add hardware</a>
            </x-slot:actions>
        @endif
    </x-page-header>
    <x-admin.flash />
    <div id="hardwareList" data-mh-read-again="{{ $readAgain }}">
        <x-card title="Hardware" id="hardwareTitle" flush testid="hardware">
            @if ($hardware === [])
                <x-empty testid="noHardware">
                    Nothing is attached or placed yet. Add a reader, then scan its set-up code at the reader.
                </x-empty>
            @else
                <x-table label="Hardware" :headings="['Name', 'Kind', 'Where', 'Heartbeat', 'Says it is', 'Shows', 'Demonstration']" :actions="$mayManage">
                    @foreach ($hardware as $piece)
                        @php($working = $piece->state === HardwareState::Working)
                        @php($retired = $piece->state === HardwareState::Retired)
                        <tr data-testid="hardwareRow">
                            <td>{{ $piece->name }}</td>
                            <td>{{ HardwareWords::kind($piece->kind) }}</td>
                            <td data-testid="hardwareWhere">{{ HardwareWords::where($piece) }}</td>
                            <td data-testid="hardwareHeartbeat">
                                <span @class(['badge', 'me-1', 'bg-success' => $working && ! $piece->heartbeat->quiet, 'bg-warning' => $working && $piece->heartbeat->quiet, 'bg-secondary' => ! $working]) aria-hidden="true"></span>
                                {{ HardwareWords::heartbeat($piece, $now) }}
                                @if ($piece->heartbeat->quiet)
                                    <span class="badge bg-warning-lt" data-testid="hardwareOverdue">Overdue</span>
                                @endif
                                @if ($piece->setUpEndsAt !== null)
                                    <div class="form-hint" data-testid="hardwareCodeWaits">A set-up code works until {{ $moments->show($piece->setUpEndsAt) }}.</div>
                                @endif
                            </td>
                            <td data-testid="hardwareSaysItIs">{{ $piece->saysItIs === null ? 'Nothing yet' : trim($piece->saysItIs->name.' '.($piece->saysItIs->version ?? '')) }}</td>
                            <td data-testid="hardwareShows">{{ $piece->screen->layout === '' ? 'Its own words' : $piece->screen->layout }}</td>
                            <td data-testid="hardwareDemonstration">
                                @if ($piece->demonstration === null)
                                    None
                                @else
                                    <span class="badge bg-danger-lt" data-testid="hardwareInDemonstration">In a demonstration</span>
                                    {{ ReaderDemonstrations::titleOf($piece->demonstration->name) }}, until {{ $moments->show($piece->demonstration->endsAt) }}.
                                    <div class="form-hint">It lets nobody in until the demonstration ends.</div>
                                @endif
                            </td>
                            @if ($mayManage)
                                <td>
                                    @if (! $retired)
                                        @if (HardwareWords::mayBeSetUp($piece))
                                            <form method="post" action="{{ route('admin.hardware.setUp', ['hardwareId' => $piece->id]) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-primary" data-testid="setUpHardware">Set up</button>
                                            </form>
                                            <div class="form-hint">Scan the code at the reader, or type it on its set-up page. It works once, for ten minutes.</div>
                                        @else
                                            <p class="form-hint mb-1" data-testid="hardwareWorkingNote">{{ HardwareWords::WORKING_NOT_SET_UP }}</p>
                                        @endif
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.screen', ['hardwareId' => $piece->id]) }}" data-mh-modal data-testid="changeScreen">Change what it shows</a>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.demonstration', ['hardwareId' => $piece->id]) }}" data-mh-modal data-testid="startDemonstration">{{ $piece->demonstration === null ? 'Start a demonstration' : 'Change the demonstration' }}</a>
                                        @if ($piece->demonstration !== null)
                                            <x-confirm-action :id="'endDemonstration'.$loop->index" testid="endDemonstration" label="End the demonstration" :title="'End the demonstration on '.$piece->name.'?'" confirm="End it" method="delete" tone="primary" small
                                                              :action="route('admin.hardware.endDemonstration', ['hardwareId' => $piece->id])">
                                                <p class="mb-0">It goes back to checking codes and letting people in as usual.</p>
                                            </x-confirm-action>
                                        @endif
                                        @if ($working)
                                            <x-confirm-action :id="'cutOff'.$loop->index" testid="cutOffHardware" label="Cut off" :title="'Cut off '.$piece->name.'?'" confirm="Cut it off" method="delete" small
                                                              :action="route('admin.hardware.cutOff', ['hardwareId' => $piece->id])">
                                                <p class="mb-0">It stops working at once. Set it up again to bring it back. You may be asked to confirm it is you.</p>
                                            </x-confirm-action>
                                        @endif
                                        <x-confirm-action :id="'retire'.$loop->index" testid="retireHardware" label="Retire" :title="'Retire '.$piece->name.'?'" confirm="Retire it" method="delete" small
                                                          :action="route('admin.hardware.retire', ['hardwareId' => $piece->id])">
                                            <p class="mb-0">For hardware that is gone. It stops working at once and stays on this list as retired. You may be asked to confirm it is you.</p>
                                        </x-confirm-action>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <div class="card-footer">
                <p class="form-hint mb-0">Moving hardware to a tool, a room or an event is not built yet, so every piece is placed nowhere for now.</p>
                @if ($more)
                    <p class="form-hint mb-0" data-testid="hardwareMore">There is more hardware than this page reads, so some may be missing.</p>
                @endif
            </div>
        </x-card>
    </div>
</x-layouts.admin>
