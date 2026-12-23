{{--
    A session's roster on the admin's side: the session's title and facts, the roster, each row with its one
    button and More, and Submit attendance under it, with the Class time card last (EVT-9, EVT-10). $rosterLine
    says which roster type the class's instructors use where it is not the standard roster, null for none;
    $facts the class's facts; $rows the roster, or $rosterRefused its refusal, drawn in its place; $submit the
    box that counts what is about to be submitted, with its label, drawn disabled where the server says the
    admin may not submit; $submitted the moment attendance was submitted, which the page says; $permitted
    whether the admin may take the attendance and may still change it, the button and the sheet's acts drawn
    disabled with the kit's sentence where not; $early a check-in answered as too early, drawn as the kit's
    confirm box with the server's words and one button; $classTime the Class time card's entries, for a timed
    class alone; $signing whether a person waiting to sign has Show code to sign on their row and Email the link
    on their sheet, while the session is not canceled and its attendance not submitted; $refused a refusal of a
    press, drawn beside it in the server's words, a row's in that row, Submit's over its button, one that names
    no place as a notice. Every press acts in place by the parts the teaching card draws and names, which this
    page draws too, each always, empty where it shows nothing; Submit's confirm redraws them all, and the code's
    modal redraws them when it closes. The roster is drawn as it was when the page was loaded.
--}}
@use('App\Support\Admin\IdempotencyKeys')
<x-layouts.admin :title="$session->title">
    <x-slot:scripts>
        @if (($signing['rows'] ?? []) !== [])
            <script src="/assets/portal/walkIn.js?v={{ (int) filemtime(public_path('assets/portal/walkIn.js')) }}" defer></script>
        @endif
    </x-slot:scripts>
    <x-page-header :title="$session->title" :back="$back" back-label="Session">{{ $rosterLine ?? '' }}
        @if (($session->documents ?? []) !== [])
            <span class="d-block">@include('portal.documents.carried', ['documents' => $session->documents, 'layout' => 'inline', 'testid' => 'classDocuments'])</span>
        @endif
    </x-page-header>
    @if ($refused['page'] !== null)
        <x-refusal :refusal="$refused['page']" notice />
    @endif
    <div id="cardEarly" data-mh-part>
        @if ($early !== null)
            @include('admin.sessions.earlyCheckIn', ['early' => $early])
        @endif
    </div>
    <div id="cardFacts" data-mh-part>
        @if ($submitted !== null)
            <p class="mb-3" data-testid="attendanceSubmitted">Attendance submitted <x-moment :at="$submitted" /></p>
        @endif

        @if ($facts !== [])
            <x-facts class="mb-3" testid="eventFacts">
                @foreach ($facts as $fact)
                    <x-facts.fact :label="$fact['label']" :value="$fact['value']" />
                @endforeach
            </x-facts>
        @endif
    </div>

    <div id="cardRoster" data-mh-part>
    @if ($rosterRefused !== null)
        <div data-testid="rosterRefused"><x-refusal :refusal="$rosterRefused" /></div>
    @elseif ($rows === [])
        <x-empty icon="user" testid="nobodyRegistered">No one is registered.</x-empty>
    @else
        @include('portal.teaching.levelCounts', ['session' => $session, 'lines' => array_map(static fn (array $row): \App\Support\Sessions\RosterLine => $row['line'], $rows)])
        <x-feature::sessions.roster label="Registered">
            @foreach ($rows as $row)
                <x-feature::sessions.roster.row :id="'rosterRow-'.$row['line']->registrationId" :name="$row['line']->name" :guests="$row['line']->guests" :signed="$row['line']->signed"
                              :checked-in-at="$row['line']->checkedInAt" :completed="$row['line']->completed" :not-completed="$row['line']->notCompletedAt !== null" :not-completed-before="$row['line']->notCompletedBefore !== null" :messages="$row['line']->messageCount ?? 0" :no-show="$row['line']->noShow"
                              :late="$row['line']->late" :left-early="$row['line']->leftEarly" :photo="$row['photo']" :photo-href="$row['photoHref']" :permitted="$permitted"
                              :check-in="$row['checkIn']" :key="$row['key']" :arrived="$row['line']->arrived"
                              :completion="$row['completion']" :completion-form="$row['completionForm']" :earned="$row['earned']"
                              :completion-tag="\App\Support\Admin\RecordTags::forForm(request(), \App\Services\Sessions\RosterActions::form('completion', $row['line']->registrationId), $row['line']->registrationTag)"
                              :guests-present="$row['line']->guestsPresent" :more="$row['more']" :messages-href="$row['messagesHref']" :unread="$row['unread']"
                              :signing="$row['signing']" :sent="$row['sent']" :refusal="$refused['rows'][$row['line']->registrationId] ?? null"
                              :waiting-line="$row['line']->waitingLine()" :level="($session->severalPricingLevels ?? false) ? $row['line']->level : null" />
            @endforeach
        </x-feature::sessions.roster>
    @endif
    </div>

    <div id="cardBar" data-mh-part>
        @if ($submit !== null)
            <div class="mt-4" data-testid="submitAttendance">
                @if ($refused['submit'] !== null)
                    <div data-testid="submitRefused"><x-refusal :refusal="$refused['submit']" /></div>
                @endif
                <x-permitted-action :when="$session->maySubmitAttendance === true" :label="$submit['label']" testid="submitBox">
                    <x-confirm-action id="submitAttendanceBox" :label="$submit['label']" :title="$submit['label'].'?'" :confirm="$submit['label']" tone="primary"
                                      :action="$submit['action']" testid="submitBox" :target="\App\Http\Controllers\Admin\Sessions\ShowAttendance::WHOLE" :etag="$submit['etag'] ?? ''">
                        <x-slot:fields>
                            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $submit['key'] }}">
                        </x-slot:fields>
                        <p class="mb-0" data-testid="submitCounts">{{ $submit['words'] }}@if ($submit['paying'] !== null)<br><span data-testid="submitPaying">{{ $submit['paying'] }}</span>@endif</p>
                    </x-confirm-action>
                </x-permitted-action>
            </div>
        @endif
    </div>

    @if ($classTime !== null)
        @include('admin.sessions.classTime')
    @endif
</x-layouts.admin>
