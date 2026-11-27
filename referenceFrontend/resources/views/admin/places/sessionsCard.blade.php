{{--
    The Sessions card of a tool's page (ACC-9, ACC-13), under the Hardware card, as $sessions says
    (App\Http\Controllers\Admin\Places\ToolSessions): who used the tool, newest first, twenty at a time:
    the person, when the session started and ended, how long it ran and how it ended. An open session
    reads In use under Ended and its length so far. A person the server gave as null is not shown. Under
    the rows, Older, where there is a later page. "Nobody has used this tool yet." for none. For a person
    who may not read the access record the card says they can't see who used the tool and nothing is
    read. Where the server asks the person to confirm it is them first, the card says so, and Confirm it's
    you opens the page again by its address to ask it. A refusal of the read is drawn in the server's words.
    The card is the part #placeSessions, which Older redraws in place, the address following; with script
    off it is a plain link.
--}}
@use('App\Http\Controllers\Admin\Places\ToolSessions')
@use('App\Support\Admin\ToolSessionWords')
<x-card title="Sessions" id="placeSessionsTitle" part="placeSessions" flush testid="placeSessions">
    @if (! $sessions['shown'])
        <x-empty testid="placeSessionsNoPermission">You can't see who used this tool.</x-empty>
    @elseif ($sessions['confirmFirst'])
        <x-empty testid="placeSessionsConfirmFirst">
            Sessions are shown once you confirm it is you.
            <x-slot:action>
                <x-button variant="primary" :href="(route('admin.tools.show', ['placeId' => $place->id, ToolSessions::SHOW => '1'])).'#placeSessions'" testid="placeSessionsConfirm" data-mh-page>Confirm it's you</x-button>
            </x-slot:action>
        </x-empty>
    @elseif ($sessions['refused'] !== null)
        <div class="card-body"><x-refusal :refusal="$sessions['refused']" /></div>
    @elseif ($sessions['list']->items === [])
        <x-empty testid="noPlaceSessions">Nobody has used this tool yet.</x-empty>
    @else
        <x-table label="Sessions" :headings="['Person', 'Started', 'Ended', 'Length', 'How it ended']">
            @foreach ($sessions['list']->items as $session)
                <tr data-testid="placeSession" data-id="{{ $session->id }}">
                    <td data-testid="placeSessionPerson">{{ $session->person?->name ?? '—' }}</td>
                    <td><x-moment :at="$session->startedAt" /></td>
                    <td data-testid="placeSessionEnded">
                        @if ($session->open)
                            <span class="badge bg-success-lt">In use</span>
                        @else
                            <x-moment :at="$session->endedAt" />
                        @endif
                    </td>
                    <td data-testid="placeSessionLength">{{ ToolSessionWords::length($session->seconds) }}</td>
                    <td data-testid="placeSessionEnding">{{ $session->open ? '—' : ToolSessionWords::ending($session) }}</td>
                </tr>
            @endforeach
        </x-table>
        @if ($sessions['list']->nextCursor !== null)
            <div class="card-footer text-end">
                <a class="btn btn-outline-secondary" href="{{ route('admin.tools.show', ['placeId' => $place->id, ToolSessions::CURSOR => $sessions['list']->nextCursor]) }}" rel="next" data-mh-target="{{ \App\Http\Controllers\Admin\Places\ToolSessions::PART }}" data-testid="placeSessionsOlder">Older</a>
            </div>
        @endif
    @endif
</x-card>
