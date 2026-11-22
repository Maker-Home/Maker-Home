{{--
    One door kept unlocked by itself (EVT-39), under its door in admin/shared/eventAccessFields.blade.php,
    which it is included from and whose values it reads ($group, $id, $unlockLine, $unlockFaults,
    $unlockLimit, $unlockHint): a tick "Keep unlocked", "for" hours and minutes, the hours offered up to the
    limit, and the hint. $unlockAreaId is the door's area, $unlockDepth how far the line is stepped in, and
    $unlockShownWhen the rule that shows it only while its door is ticked (public/assets/formFits.js), null
    where the door's list is drawn disabled and the line with it. The pair carries the seconds it was drawn
    from. A refusal at the door's unlock is drawn under the line in the server's words.
--}}
@use('App\Support\Admin\EventAccessWords')
@use('App\Support\Admin\Events\EventAccessFields as F')
@php
    $unlockName = $group.'['.F::UNLOCK.']['.$unlockAreaId.']';
    $unlock = $unlockLine($unlockAreaId);
    $unlockFault = $unlockFaults[$unlockAreaId] ?? null;
    $unlockId = $id('unlock-'.$unlockAreaId);
@endphp
<div class="mh-inside-{{ min($unlockDepth, 3) }} mb-2" @if ($unlockShownWhen !== null) data-mh-shown-when="{{ $unlockShownWhen }}" @endif data-testid="eventAccessUnlock">
    <div class="d-flex flex-wrap align-items-center gap-2">
        <label class="form-check mb-0">
            <input class="form-check-input" type="checkbox" name="{{ $unlockName }}[on]" value="1" @checked($unlock['on']) aria-describedby="{{ $unlockId }}-hint" data-testid="eventAccessUnlockOn">
            <span class="form-check-label">{{ EventAccessWords::KEEP_UNLOCKED }}</span>
        </label>
        <span>{{ EventAccessWords::FOR }}</span>
        <input type="number" min="0" @if ($unlockLimit !== null) max="{{ intdiv($unlockLimit, F::HOUR) }}" @endif step="1" inputmode="numeric" @class(['form-control', 'form-control-sm', 'w-auto', 'is-invalid' => $unlockFault !== null])
               name="{{ $unlockName }}[hours]" value="{{ $unlock['hours'] }}" aria-label="{{ EventAccessWords::HOURS }}" aria-describedby="{{ $unlockId }}-hint{{ $unlockFault !== null ? ' '.$unlockId.'-error' : '' }}" @if ($unlockFault !== null) aria-invalid="true" @endif data-testid="eventAccessUnlockHours">
        <span>{{ EventAccessWords::HOURS }}</span>
        <input type="number" min="0" max="59" step="1" inputmode="numeric" @class(['form-control', 'form-control-sm', 'w-auto', 'is-invalid' => $unlockFault !== null])
               name="{{ $unlockName }}[minutes]" value="{{ $unlock['minutes'] }}" aria-label="{{ EventAccessWords::MINUTES }}" aria-describedby="{{ $unlockId }}-hint" data-testid="eventAccessUnlockMinutes">
        <span>{{ EventAccessWords::MINUTES }}</span>
        <input type="hidden" name="{{ $unlockName }}[{{ F::UNLOCK_DRAWN }}]" value="{{ $unlock['seconds'] }}">
    </div>
    @if ($unlockFault !== null)
        <div class="invalid-feedback d-block" id="{{ $unlockId }}-error" data-testid="eventAccessUnlockFault">{{ $unlockFault }}</div>
    @endif
    <div class="form-hint" id="{{ $unlockId }}-hint">{{ $unlockHint }}</div>
</div>
