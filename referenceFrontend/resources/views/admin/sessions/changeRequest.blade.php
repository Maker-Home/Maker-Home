{{--
    An instructor's request to move or cancel a class, a record's page with no field of its own: the card
    Request under its head, with Approve where Save would stand and Decline in More (EVT-11, ADM-1). $steps is
    the way back and the stepping; $approveKey Approve's idempotency key, its form carrying the request's tag,
    with Approve anyway beside it after a double booking, which sends the double booking allowed; $session the
    class, linked to its page; $rows what a move asks, the date and time and the areas as they stand and as
    asked, side by side; $fromList the address the page was opened from, which each act keeps, so the page they
    come back to still steps. Approve and Decline are offered while the request waits, each drawn disabled where
    the admin may not make its call; a request decided or withdrawn offers neither and draws no More. A refusal
    of Approve, or a double booking as the session's forms draw it, stands under the head, and Approve and
    Decline's save act in place, each redrawing the head and the part under it.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Sessions\ApproveChangeRequest')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Http\Controllers\Admin\Sessions\ShowChangeRequest')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Sessions\ChangeRequestWords')
@php
    $refusal = $faults->refusalFor(ApproveChangeRequest::FORM);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $pending = ChangeRequestWords::pending($asked->state);
    $at = ['sessionId' => $session->id, 'sessionChangeRequestId' => $asked->id];
    $verb = ChangeRequestWords::verb($asked->type);
    $tone = ChangeRequestWords::stateTone($asked->state);
@endphp
<x-layouts.admin :title="ShowChangeRequest::TITLE">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="ShowChangeRequest::TITLE" :steps="$steps" part="requestHead" :tone="$tone">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="requestStatus">{{ ChangeRequestWords::state($asked->state) }}</x-status>
        </x-slot:line>
        @if ($pending)
            <x-slot:actions>
                <x-dropdown.item :href="route('admin.sessions.changeRequests.decline', [...$at, ...$fromList])" modal :target="\App\Http\Controllers\Admin\Sessions\ShowChangeRequest::WHOLE" testid="decline" operation="declineSessionChangeRequest">Decline</x-dropdown.item>
            </x-slot:actions>
            <x-slot:act>
                <form method="post" action="{{ route('admin.sessions.changeRequests.approve', [...$at, ...$fromList]) }}" class="d-inline-flex gap-2" data-testid="approveForm" data-mh-target="{{ \App\Http\Controllers\Admin\Sessions\ShowChangeRequest::WHOLE }}">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $approveKey }}">
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ApproveChangeRequest::FORM, $asked->etag)" />
                    @if ($doubleBooked)
                        <x-button small :name="SessionInput::DOUBLE_BOOKING" value="1" testid="approveAnyway" operation="approveSessionChangeRequest">Approve anyway</x-button>
                    @endif
                    <x-button small variant="primary" testid="approve" operation="approveSessionChangeRequest">Approve</x-button>
                </form>
            </x-slot:act>
        @endif
    </x-record-head>

    <div id="requestBody" class="mh-record" data-mh-part>
        @if ($refusal !== null && ! $doubleBooked)
            <div data-testid="approveRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        @include('admin.sessions.doubleBooking', ['refusal' => $refusal])

        @if (! $pending)
            <x-alert :tone="ChangeRequestWords::stateTone($asked->state)" :title="ChangeRequestWords::state($asked->state)" role="status" data-testid="requestDecided">
                <p class="mb-0">
                    @if ($asked->decidedBy !== null)By {{ $asked->decidedBy->name }}, @endif<x-moment :at="$asked->decidedAt" />
                </p>
                @if ($asked->declineReason !== null)
                    <p class="mb-0 mt-1" data-testid="declineReason">{{ $asked->declineReason }}</p>
                @endif
            </x-alert>
        @endif

        <x-record-section id="requestSection" title="Request" testid="requestSection">
            @if ($rows !== [])
                <x-card title="Move" id="requestMove" testid="requestMove" flush :level="3">
                    <x-table label="The move" :headings="['Field', 'Now', 'Asked']">
                        @foreach ($rows as $row)
                            <tr data-testid="moveRow">
                                <td>{{ $row['label'] }}</td>
                                @foreach (['now', 'asked'] as $side)
                                    <td>
                                        @if (is_array($row[$side]))
                                            <x-moment :at="$row[$side][0]" />@if ($row[$side][1] !== null) to <x-moment :at="$row[$side][1]" />@endif
                                        @else
                                            {{ $row[$side] ?? '—' }}
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </x-table>
                </x-card>
            @elseif ($verb === 'cancel')
                <x-card title="Cancel" id="requestCancel" testid="requestCancel" :level="3">
                    <p class="mb-0">Cancel the class.</p>
                </x-card>
            @endif
            <x-slot:side>
                <x-card title="Request" id="requestSummary" testid="requestSummary" :level="3">
                    <dl class="mb-0">
                        <dt>Class</dt>
                        <dd><a href="{{ route('admin.sessions.show', ['sessionId' => $session->id]) }}" data-testid="requestSession">{{ $session->title }}</a></dd>
                        <dt>Asked by</dt>
                        <dd data-testid="requestedBy">{{ $asked->requestedBy->name ?? '—' }}</dd>
                        <dt>Asked</dt>
                        <dd><x-moment :at="$asked->createdAt" /></dd>
                        <dt>Status</dt>
                        <dd data-testid="requestState">{{ ChangeRequestWords::state($asked->state) }}</dd>
                        <dt>Reason</dt>
                        <dd class="mb-0" data-testid="requestReason">{{ $asked->reason }}</dd>
                    </dl>
                </x-card>
            </x-slot:side>
        </x-record-section>
    </div>
</x-layouts.admin>
