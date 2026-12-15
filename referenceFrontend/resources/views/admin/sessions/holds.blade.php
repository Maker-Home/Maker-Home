{{--
    The seats being held at a session, on the admins' page of it (admin/sessions/show.blade.php, SEC-13),
    drawn only for an admin who may call listSessionPurchases ($holds['shown'],
    App\Http\Controllers\Admin\Sessions\SessionHolds): each open purchase of seats with its seats, the guests
    it brings among them, since and
    until when, and whether it is being paid, the newest first. It names nobody. "Let go" on each, an
    "are you sure" box, drawn disabled for an admin who may not call cancelSessionPurchase. A refusal of the list or of letting one
    go is drawn in the server's words. It is drawn in the part #eventHolds, always, so a press can redraw
    it, and Release redraws it with the summary's seats (ShowSession::HOLDS).
--}}
@use('App\Http\Controllers\Admin\Sessions\LetHoldGo')
<div id="eventHolds" data-mh-part>
@if ($holds['shown'])
    @php
        $letGoRefused = $faults->refusalFor(LetHoldGo::FORM);
    @endphp
    <section class="card mt-3" aria-labelledby="holdsTitle" data-testid="holds">
        <div class="card-header">
            <h2 class="card-title" id="holdsTitle">Seats being held</h2>
        </div>
        @if ($letGoRefused !== null)
            <div class="card-body pb-0"><x-refusal :refusal="$letGoRefused" /></div>
        @endif
        @if ($holds['refused'] !== null)
            <div class="card-body"><x-refusal :refusal="$holds['refused']" /></div>
        @elseif ($holds['list']->items === [])
            <div class="card-body"><x-empty icon="calendar-event" testid="noHolds">No seats are being held.</x-empty></div>
        @else
            <x-table label="Seats being held" :headings="['Seats', 'Since', 'Until', 'Paying', 'Release']" :actions="true">
                @foreach ($holds['list']->items as $hold)
                    <tr data-testid="hold">
                        <td>{{ $hold->quantity }}</td>
                        <td><x-moment :at="$hold->createdAt" /></td>
                        <td><x-moment :at="$hold->expiresAt" /></td>
                        <td>{{ $hold->paymentUnderWay ? 'Yes' : 'No' }}</td>
                        <td>
                            <x-permitted-action operation="cancelSessionPurchase" label="Release" testid="letHoldGo" small>
                                <x-confirm-action :id="'letHoldGo'.$hold->id" testid="letHoldGo" label="Release" title="Release these seats?"
                                                  confirm="Release the seats" small :keep="route('admin.sessions.show', ['sessionId' => $session->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())], false)"
                                                  :action="route('admin.sessions.holds.cancel', ['sessionId' => $session->id, 'purchaseId' => $hold->id, ...\App\Http\Controllers\Admin\Programs\ChangeProgram::listOf(request())])" :target="\App\Http\Controllers\Admin\Sessions\ShowSession::HOLDS">
                                    <p>The seats are free immediately for someone else. Whoever held them is not told.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </section>
@endif
</div>
