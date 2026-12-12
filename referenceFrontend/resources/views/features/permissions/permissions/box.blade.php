{{--
    One cell or extra tick of a row of the permissions (<x-feature::permissions.permissions>). A cell with nothing under it is a
    grey dash that says "No delete in Recurring items". On a form a box is one tick box for every single
    permission under it, ticked when all are given and half-ticked when some are; it carries no name, so it
    is never sent, and it is drawn disabled until public/assets/permissions.js enables it, but where the
    maker lacks, or the reach can't carry, everything under it. Read only it is a mark: filled, half filled,
    clear, amber on a key's page where something under it is given and not usable now, and on the list of
    permissions a neutral mark. A cell's word (View, Create...) shows beside it on a phone; a tick's label
    always, and after it the information mark of a tick that has a sentence (<x-feature::permissions.permissions.info>). A cell's
    words show when the pointer or the focus is on it; a cell's sentence is shown by its mark where the row
    is opened. `shown` is what the
    component draws, `row` its row, `box` the cell or the tick.
--}}
@props(['shown', 'row', 'box'])
@use('App\Support\Admin\Permissions\PermissionsMode')
@use('App\Support\Admin\Permissions\PermissionsShown')
@php
    $boxId = $shown->boxId($row, $box);
    $given = $shown->givenOf($box);
    $words = $shown->boxWords($box);
    $withheld = $shown->boxWithheld($box);
    $unusable = $shown->unusable($box);
    $place = $box->tick ? 'tick' : 'cell';
@endphp
@if ($box->isEmpty())
    @php($dash = PermissionsShown::dashWords($box, $row))
    <span class="mh-perms__cell mh-perms__cell--dash" title="{{ $dash }}" data-testid="{{ $boxId }}"><span aria-hidden="true">&ndash;</span><span class="visually-hidden">{{ $dash }}</span></span>
@else
    <span @class(['mh-perms__'.$place, 'mh-perms__'.$place.'--withheld' => $withheld]) @if ($box->tick && $words !== null) title="{{ $words }}" @endif data-mh-perms-box-of="{{ $boxId }}" data-testid="{{ $boxId }}">
        @if ($shown->mode->sets())
            <input type="checkbox" class="form-check-input" id="{{ $boxId }}" data-mh-perms-box data-mh-perms-state="{{ $given->value }}" @if ($withheld) data-mh-perms-withheld @endif @checked($given === \App\Support\Admin\Permissions\GrantCoverage::All) disabled @if ($words !== null) aria-describedby="{{ $boxId }}-words" @endif>
            <label @class(['mh-perms__label', 'mh-perms__label--cell' => ! $box->tick]) for="{{ $boxId }}">@if ($box->tick){{ $box->label }}@else<span class="mh-perms__cell-word">{{ $box->label }}</span><span class="visually-hidden"> {{ $row->title }}</span>@endif</label>
        @else
            <span class="mh-perms__mark mh-perms__mark--{{ $shown->mode === PermissionsMode::Catalogue ? 'neutral' : ($unusable ? 'unusable' : $given->value) }}" role="img" aria-label="{{ $box->label }}{{ $box->tick ? '' : ' '.$row->title }}: {{ $shown->markWords($given, $unusable) }}" data-mh-perms-state="{{ $given->value }}"></span>
            <span @class(['mh-perms__label', 'mh-perms__label--cell' => ! $box->tick]) aria-hidden="true">@if ($box->tick){{ $box->label }}@else<span class="mh-perms__cell-word">{{ $box->label }}</span>@endif</span>
        @endif
        @if ($box->tick && $box->sentence !== null)
            <x-feature::permissions.permissions.info :id="$boxId.'-about'" :about="$box->label" :sentence="$box->sentence" />
        @endif
        @if (! $box->tick && $words !== null)
            <span class="mh-perms__hint">
                <small class="mh-perms__words" id="{{ $boxId }}-words" data-mh-perms-words>{{ $words }}</small>
            </span>
        @elseif ($words !== null)
            <small class="mh-perms__words mh-perms__words--tick" id="{{ $boxId }}-words" data-mh-perms-words>{{ $words }}</small>
        @endif
    </span>
@endif
