{{--
    Who can come (docs/design.md R570, AGE-4): one section, drawn alike on a program's form and on a general
    session's form, and read only on a class, whose program it belongs to. Its rows are of one type and one
    look, each a question with plain choices: first its Audience, everyone or members only;
    then one row for each age band, on their own, with a guardian, or not at all. It is sent with the rest
    of the form as `whoCanCome` (App\Support\Admin\Sessions\WhoCanComeForm).

    `group` is who can come as the API answered it, or as a new record starts
    (WhoCanComeForm::newGroup()), each of the organization's age bands on its own. `form` is the form's name, which
    a refusal names, and `faults` what the last press left. With `readOnly` the rows are words and not
    choices, and `program` is where they are changed, a link drawn under them. `testid` names the section.
--}}
@props(['form', 'faults', 'group' => null, 'readOnly' => false, 'program' => null, 'testid' => 'whoCanCome'])
@use('App\Http\Controllers\Admin\Programs\ProgramWords')
@use('App\Support\Admin\Sessions\WhoCanComeForm')
@php
    $field = WhoCanComeForm::FIELD;
    $audience = $group === null ? 'everyone' : ($group->audience instanceof \BackedEnum ? $group->audience->value : (string) $group->audience);
    $bands = $group === null ? [] : array_map(static fn (\App\ApiClient\WhoCanComeLine $line): array => [
        'fromAge' => $line->fromAge,
        'untilAge' => $line->untilAge,
        'line' => $line->line instanceof \BackedEnum ? $line->line->value : (string) $line->line,
    ], $group->ageLines);
    $sent = old($field);
    if (! $readOnly && $faults->form === $form && is_array($sent)) {
        $audience = is_string($sent['audience'] ?? null) ? $sent['audience'] : $audience;
        foreach ($bands as $place => $band) {
            $given = $sent['ageLines'][$place]['line'] ?? null;
            if (is_string($given)) {
                $bands[$place]['line'] = $given;
            }
        }
    }
    $fault = static fn (string $at): ?string => $faults->fieldFor($form, $field.'.'.$at);
@endphp
<fieldset {{ $attributes->class(['mb-3']) }} data-testid="{{ $testid }}">
    <legend class="form-label">Who can attend</legend>
    @if ($readOnly)
        <dl class="row mb-0">
            <dt class="col-6">Audience</dt>
            <dd class="col-6" data-testid="{{ $testid }}-audience">{{ WhoCanComeForm::AUDIENCES[$audience] ?? $audience }}</dd>
            @foreach ($bands as $band)
                <dt class="col-6">{{ ProgramWords::band($band['fromAge'], $band['untilAge']) }}</dt>
                <dd class="col-6">{{ ProgramWords::line($band['line']) }}</dd>
            @endforeach
        </dl>
        @if ($program !== null)
            <p class="form-hint mb-0" data-testid="{{ $testid }}-program">It is set on the program, for every class of it. <a href="{{ $program }}">Edit it on the program</a>.</p>
        @endif
    @else
        @if ($group !== null)
            <input type="hidden" name="{{ WhoCanComeForm::DRAWN }}" value="{{ WhoCanComeForm::drawnFrom($group) }}">
        @endif
        <x-choices :name="$field.'[audience]'" :id="$form.'-whoCanCome-audience'" label="Audience" :choices="WhoCanComeForm::AUDIENCES" :value="$audience" class="mb-3" data-testid="{{ $testid }}-audience" />
        @if ($fault('audience') !== null)
            <div class="invalid-feedback d-block mb-3">{{ $fault('audience') }}</div>
        @endif
        @foreach ($bands as $place => $band)
            @php($lineFault = $fault('ageLines.'.$place.'.fromAge') ?? $fault('ageLines.'.$place.'.line'))
            <input type="hidden" name="{{ $field }}[ageLines][{{ $place }}][fromAge]" value="{{ $band['fromAge'] }}">
            <x-choices :name="$field.'[ageLines]['.$place.'][line]'" :id="$form.'-whoCanCome-'.$place" :label="ProgramWords::band($band['fromAge'], $band['untilAge'])"
                       :choices="ProgramWords::LINES" :value="$band['line']" class="mb-3" data-testid="{{ $testid }}-band-{{ $place }}" />
            @if ($lineFault !== null)
                <div class="invalid-feedback d-block mb-3">{{ $lineFault }}</div>
            @endif
        @endforeach
    @endif
</fieldset>
