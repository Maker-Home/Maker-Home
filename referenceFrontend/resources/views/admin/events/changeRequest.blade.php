{{--
    An instructor's request to move or cancel a class (App\Http\Controllers\Admin\Events\ShowChangeRequest,
    EVT-11): the class by its title ($event), linked to its page; who asked, the day and the reason
    ($asked); what is asked, a move as $rows side by side (each meeting and the area as they stand and as
    asked), a cancel in words. While it waits, Approve, a form with its idempotency key ($approveKey), and
    Decline, which opens its form in the modal, each drawn disabled where the admin may not
    make its call (approveEventChangeRequest, declineEventChangeRequest). A double booking answered to Approve is drawn as the
    event's forms draw it (admin.events.doubleBooking), with Approve anyway beside Approve, which sends the
    double booking allowed; any other refusal is drawn at the top in the server's words. A request decided
    or withdrawn says how it stands, by whom and when, with the admin's words where it was declined, and
    offers nothing. Approve and Decline's save act in place: each redraws the head, with its actions, and
    everything under it (ShowChangeRequest::WHOLE), Approve's refusal drawn under the head.
--}}
@use('App\ApiClient\EventChangeRequestState')
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Admin\Events\ApproveChangeRequest')
@use('App\Http\Controllers\Admin\Events\EventInput')
@use('App\Http\Controllers\Admin\Events\ShowChangeRequest')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Events\ChangeRequestWords')
@php
    $refusal = $faults->refusalFor(ApproveChangeRequest::FORM);
    $doubleBooked = $refusal?->knownCode() === RefusalCode::AreaClash;
    $pending = ChangeRequestWords::pending($asked->state);
    $at = ['eventId' => $event->id, 'eventChangeRequestId' => $asked->id];
    $verb = ChangeRequestWords::verb($asked->type);
@endphp
<x-layouts.admin :title="ShowChangeRequest::TITLE">
    <x-page-header :title="ShowChangeRequest::TITLE" :back="route('admin.events.index')" back-label="Events" id="requestHead" data-mh-part>
        <a href="{{ route('admin.events.show', ['eventId' => $event->id]) }}" data-testid="requestClass">{{ $event->title }}</a>
        @if ($pending)
            <x-slot:actions>
                <form method="post" action="{{ route('admin.events.changeRequests.approve', $at) }}" class="d-inline" data-testid="approveForm" data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowChangeRequest::WHOLE }}">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $approveKey }}">
                    <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), ApproveChangeRequest::FORM, $asked->etag)" />
                    @if ($doubleBooked)
                        <x-permitted-action operation="approveEventChangeRequest" label="Approve anyway" testid="approveAnyway">
                            <button type="submit" class="btn btn-warning" name="{{ EventInput::DOUBLE_BOOKING }}" value="1" data-testid="approveAnyway">Approve anyway</button>
                        </x-permitted-action>
                    @endif
                    <x-permitted-action operation="approveEventChangeRequest" label="Approve" testid="approve">
                        <button type="submit" class="btn btn-primary" data-testid="approve">Approve</button>
                    </x-permitted-action>
                </form>
                <x-permitted-action operation="declineEventChangeRequest" label="Decline" testid="decline">
                    <a class="btn btn-outline-danger" href="{{ route('admin.events.changeRequests.decline', $at) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Events\ShowChangeRequest::WHOLE }}" data-testid="decline">Decline</a>
                </x-permitted-action>
            </x-slot:actions>
        @endif
    </x-page-header>

    @include('admin.shared.done')
    <div id="requestBody" data-mh-part>
        @if ($refusal !== null && ! $doubleBooked)
            <div data-testid="approveRefused"><x-refusal :refusal="$refusal" /></div>
        @endif
        @include('admin.events.doubleBooking', ['refusal' => $refusal])

        @if (! $pending)
            <div @class(['alert', 'alert-success' => $asked->state === EventChangeRequestState::Approved, 'alert-danger' => $asked->state === EventChangeRequestState::Declined, 'alert-secondary' => $asked->state !== EventChangeRequestState::Approved && $asked->state !== EventChangeRequestState::Declined]) role="status" data-testid="requestDecided">
                <h2 class="alert-title h4">{{ ChangeRequestWords::state($asked->state) }}</h2>
                <p class="mb-0">
                    @if ($asked->decidedBy !== null)By {{ $asked->decidedBy->name }}, @endif<x-moment :at="$asked->decidedAt" />
                </p>
                @if ($asked->declineReason !== null)
                    <p class="mb-0 mt-1" data-testid="declineReason">{{ $asked->declineReason }}</p>
                @endif
            </div>
        @endif

        <x-split>
            <x-slot:side>
                <x-card title="Request" id="requestSummary" testid="requestSummary">
                    <dl class="mb-0">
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

            @if ($rows !== [])
                <x-card title="Move" id="requestMove" testid="requestMove" flush>
                    <x-table label="The move" :headings="['', 'Now', 'Asked']">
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
                <x-card title="Cancel" id="requestCancel" testid="requestCancel">
                    <p class="mb-0">Cancel the class.</p>
                </x-card>
            @endif
        </x-split>
    </div>
</x-layouts.admin>
