{{--
    One door kept unlocked by itself, under its door in the access fields it is included from: a tick "Keep
    unlocked", "for" hours and minutes, the hours offered up to the limit, and the hint (EVT-39). $group, $id,
    $unlockLine, $unlockFaults, $unlockLimit and $unlockHint are the access fields' values it reads;
    $unlockAreaId the door's area and $unlockDepth how far the line is stepped in. The pair carries the seconds
    it was drawn from, and a refusal at the door's unlock is drawn under the line in the server's words.
--}}
@use('App\Support\Admin\SessionAccessWords')
@use('App\Support\Admin\Sessions\SessionAccessFields as F')
@php
    $unlockName = $group.'['.F::UNLOCK.']['.$unlockAreaId.']';
    $unlock = $unlockLine($unlockAreaId);
    $unlockFault = $unlockFaults[$unlockAreaId] ?? null;
    $unlockId = $id('unlock-'.$unlockAreaId);
@endphp
<div class="mh-inside-{{ min($unlockDepth, 3) }} mb-2" data-testid="eventAccessUnlock">
    <div class="d-flex flex-wrap align-items-center gap-2">
        <label class="form-check mb-0">
            <input class="form-check-input" type="checkbox" name="{{ $unlockName }}[on]" value="1" @checked($unlock['on']) aria-describedby="{{ $unlockId }}-hint" data-testid="eventAccessUnlockOn">
            <span class="form-check-label">{{ SessionAccessWords::KEEP_UNLOCKED }}</span>
        </label>
        <span>{{ SessionAccessWords::FOR }}</span>
        <input type="number" min="0" @if ($unlockLimit !== null) max="{{ intdiv($unlockLimit, F::HOUR) }}" @endif step="1" inputmode="numeric" @class(['form-control', 'form-control-sm', 'w-auto', 'is-invalid' => $unlockFault !== null])
               name="{{ $unlockName }}[hours]" value="{{ $unlock['hours'] }}" aria-label="{{ SessionAccessWords::HOURS }}" aria-describedby="{{ $unlockId }}-hint{{ $unlockFault !== null ? ' '.$unlockId.'-error' : '' }}" @if ($unlockFault !== null) aria-invalid="true" @endif data-testid="eventAccessUnlockHours">
        <span>{{ SessionAccessWords::HOURS }}</span>
        <input type="number" min="0" max="59" step="1" inputmode="numeric" @class(['form-control', 'form-control-sm', 'w-auto', 'is-invalid' => $unlockFault !== null])
               name="{{ $unlockName }}[minutes]" value="{{ $unlock['minutes'] }}" aria-label="{{ SessionAccessWords::MINUTES }}" aria-describedby="{{ $unlockId }}-hint" data-testid="eventAccessUnlockMinutes">
        <span>{{ SessionAccessWords::MINUTES }}</span>
        <input type="hidden" name="{{ $unlockName }}[{{ F::UNLOCK_DRAWN }}]" value="{{ $unlock['seconds'] }}">
    </div>
    @if ($unlockFault !== null)
        <div class="invalid-feedback d-block" id="{{ $unlockId }}-error" data-testid="eventAccessUnlockFault">{{ $unlockFault }}</div>
    @endif
    <div class="form-hint" id="{{ $unlockId }}-hint">{{ $unlockHint }}</div>
</div>
