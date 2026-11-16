{{--
    The page of a run of invitations to claim (App\Http\Controllers\Admin\Claiming\ShowClaimRun, MIG-4,
    W-72). It is a form's own page (<x-modal-page>): the Claiming page opens it in a modal, and it is a
    page of its own with script off. Before a count it asks whom to send to ($choices, $whom chosen) and
    the most to send ($most), and counts, which sends nothing. Once a dry run has counted ($counted), it
    says how many it would send, leave for later and hold back, by reason, and its form sends them, which
    may ask the person to confirm it is them; where it would send nobody, the counting form is drawn again
    under the counts. Each form carries $idempotencyKey.
--}}
@use('App\Http\Controllers\Admin\Claiming\StartClaimRun')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $refusal = $faults->refusalFor(StartClaimRun::FORM);
    $sends = $counted !== null && $counted['invited'] > 0;
    $title = $sends ? 'Send the invitations' : 'Start a run of invitations';
    $save = $sends ? ($counted['invited'] === 1 ? 'Send one invitation' : 'Send '.$counted['invited'].' invitations') : 'Count first';
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="claimRun" testid="claimRunForm" :save="$save"
                  :back="route('admin.claiming.index')" :action="$sends ? route('admin.claiming.send') : route('admin.claiming.count')"
                  :refusal="$refusal">
        <x-slot:line>{{ $sends ? 'Each person is sent a link to claim their record, members in good standing first. You may be asked to confirm it is you.' : 'Counting sends nothing. You then see how many would be sent, and send them.' }}</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        @if ($counted !== null)
            <section class="mb-3" aria-labelledby="claimRunCountsTitle" data-testid="claimRunCounts">
                <h2 class="h4" id="claimRunCountsTitle">What the run would do</h2>
                <p>To {{ $counted['sentTo'] }}, at most {{ $counted['most'] }}. Nothing was sent.</p>
                <x-facts testid="claimRunFacts">
                    <x-facts.fact label="Looked at" :value="(string) $counted['considered']" />
                    <x-facts.fact label="Would be sent" :value="(string) $counted['invited']" />
                    <x-facts.fact label="Left for a later run" :value="(string) $counted['leftForLater']" />
                </x-facts>
                @if ($counted['heldBack'] !== [])
                    <h3 class="h5 mt-3">Held back</h3>
                    <ul data-testid="claimRunHeldBack">
                        @foreach ($counted['heldBack'] as $held)
                            <li>{{ $held['reason'] }}: {{ $held['count'] }}</li>
                        @endforeach
                    </ul>
                    <p class="form-hint">A person held back claims at the door: give them a sign-in after checking a photo ID.</p>
                @endif
                @if (! $sends)
                    <p data-testid="claimRunNobody">Nobody would be sent a link now.</p>
                @endif
            </section>
        @endif
        @if ($sends)
            <input type="hidden" name="whom" value="{{ $whom }}">
            <input type="hidden" name="most" value="{{ $most }}">
            <p class="mb-0"><a href="{{ route('admin.claiming.run') }}" data-testid="countAgain">Count again with other choices</a></p>
        @else
            <fieldset class="mb-3" @if ($refusal?->concerns('whom')) aria-describedby="claimRunWhomError" @endif>
                <legend class="form-label required">Whom to send to</legend>
                @foreach ($choices as $choice)
                    <label class="form-check">
                        <input class="form-check-input" type="radio" name="whom" value="{{ $choice['value'] }}" @checked($whom === $choice['value'])>
                        <span class="form-check-label">{{ $choice['label'] }}</span>
                    </label>
                @endforeach
                <x-admin.field-error field="whom" id="claimRunWhomError" />
            </fieldset>
            @include('admin.shared.field', ['form' => StartClaimRun::FORM, 'field' => 'most', 'name' => 'most', 'label' => 'The most to send', 'type' => 'number', 'required' => true, 'autocomplete' => 'off', 'value' => $most, 'hint' => 'Never more than the settings allow in one run. The rest are left for a later run.'])
        @endif
    </x-modal-page>
</x-layouts.admin>
