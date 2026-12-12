{{--
    One row of a card of the permissions (<x-feature::permissions.permissions>): the tick before the name, which gives the four
    cells and none of the extra ticks, the name, the four cells, then after a thin rule the row's extra
    ticks in the catalogue's order, each with the information mark of its sentence where it has one, a run
    of them under the small label the catalogue gives its first ("Private details"). The name opens the row in place by a
    button, which works by script alone, so it is drawn hidden beside the name as words. Under the line,
    drawn open, the row's single permissions by column and then by tick, each column's or tick's words over
    them, with the mark of its sentence. The text a search reads is the row's name and its ticks' labels and sentences.
    `shown` is what the component draws, `row` the row.
--}}
@props(['shown', 'row'])
@use('App\Support\Admin\Permissions\GrantCoverage')
@php
    $rowGiven = $shown->givenOfRow($row);
    $bodyId = $shown->id.'-'.$row->name.'-body';
    $search = implode(' ', [$row->title, ...array_map(static fn ($tick): string => $tick->label.' '.($tick->sentence ?? ''), $row->ticks)]);
@endphp
<div class="mh-perms__row" data-mh-perms-row data-mh-perms-search="{{ $search }}" data-mh-perms-state="{{ $rowGiven->value }}" data-testid="{{ $shown->id }}Row-{{ $row->name }}">
    <div class="mh-perms__line">
        <span class="mh-perms__lead">
            @if ($shown->mode->sets())
                <input type="checkbox" class="form-check-input" data-mh-perms-row-tick data-mh-perms-state="{{ $rowGiven->value }}" aria-label="View, Create, Edit and Delete of {{ $row->title }}" @checked($rowGiven === GrantCoverage::All) disabled>
            @else
                <span class="mh-perms__mark mh-perms__mark--{{ $shown->mode === \App\Support\Admin\Permissions\PermissionsMode::Catalogue ? 'neutral' : $rowGiven->value }}" role="img" aria-label="{{ $row->title }}: {{ $shown->markWords($rowGiven) }}"></span>
            @endif
            <button type="button" class="mh-perms__name mh-perms__opener" aria-expanded="true" aria-controls="{{ $bodyId }}" data-mh-perms-open hidden>{{ $row->title }}</button>
            <span class="mh-perms__name" data-mh-perms-name>{{ $row->title }}</span>
        </span>
        @foreach ($row->cells as $cell)
            <x-feature::permissions.permissions.box :shown="$shown" :row="$row" :box="$cell" />
        @endforeach
        @if ($row->ticks !== [])
            <span class="mh-perms__ticks">
                <span class="mh-perms__tick-line">
                    @foreach ($row->ticks as $tick)
                        @if ($tick->heading !== null)
                            <span class="mh-perms__tick-heading" data-testid="{{ $shown->id }}Heading-{{ $row->name }}-{{ $tick->name }}">{{ $tick->heading }}</span>
                        @endif
                        <x-feature::permissions.permissions.box :shown="$shown" :row="$row" :box="$tick" />
                    @endforeach
                </span>
            </span>
        @endif
    </div>
    <div class="mh-perms__body" id="{{ $bodyId }}" data-mh-perms-body data-testid="{{ $shown->id }}Body-{{ $row->name }}">
        @foreach ($row->boxes() as $box)
            @continue($box->isEmpty())
            @php($words = $shown->boxWords($box))
            <div class="mh-perms__place" data-testid="{{ $shown->id }}Place-{{ $row->name }}-{{ $box->name }}">
                <p class="mh-perms__place-head">
                    <span class="mh-perms__place-name">{{ $box->label }}</span>
                    @if ($box->sentence !== null && ! $box->tick)
                        <x-feature::permissions.permissions.info :id="$shown->boxId($row, $box).'-placeAbout'" :about="$box->label.' '.$row->title" :sentence="$box->sentence" />
                    @endif
                    @if ($words !== null)
                        <small class="mh-perms__place-words" data-mh-perms-words-of="{{ $shown->boxId($row, $box) }}">{{ $words }}</small>
                    @endif
                </p>
                <ul class="mh-perms__singles">
                    @foreach ($box->permissions as $permission)
                        <x-feature::permissions.permissions.single :shown="$shown" :permission="$permission" :box="$shown->boxId($row, $box)" />
                    @endforeach
                </ul>
            </div>
        @endforeach
    </div>
</div>
