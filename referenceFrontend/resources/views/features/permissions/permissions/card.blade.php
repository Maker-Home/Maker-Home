{{--
    One area's card of the permissions (<x-feature::permissions.permissions>), drawn open. Its band is a row: the area's title, a
    heading of the screen's `level` in small upper-case letters, whose one button opens and closes the card
    and fills the row's left (aria-expanded, aria-controls the body, aria-describedby the count); then,
    beside it and never inside it, the words a search that leaves nothing says, "No match", on a form All
    and None, which give or take every permission of the card, its extra ticks among them, and the count of
    single permissions given, "65 of 71", or All while All permissions is given. The button, All and None
    work by script alone, so they are drawn hidden and the title stands as words, and without script the
    body stays open. The body holds the heads of the four columns, the rows, each group's built-in block
    under its last row, the blocks of the groups with no row under their titles, and the list "Also", whose
    title is a heading one level under the area's. `shown` is what the component draws, `card` the card,
    `level` the area's heading level.
--}}
@props(['shown', 'card', 'level' => 3])
@php
    $heading = 'h'.$level;
    $under = 'h'.($level + 1);
    $bodyId = $shown->id.'-'.$card->area.'-cardBody';
    $countId = $shown->id.'-'.$card->area.'-count';
@endphp
<div class="mh-perms__card" data-mh-perms-card data-testid="{{ $shown->id }}Card-{{ $card->area }}">
    <div class="mh-perms__band">
        <{{ $heading }} class="mh-perms__area">
            <x-button variant="link" class="mh-perms__band-button" type="button" aria-expanded="true" :aria-controls="$bodyId" :aria-describedby="$card->rows !== [] ? $countId : null" data-mh-perms-card-open hidden>{{ $card->title }}</x-button>
            <span class="mh-perms__area-name" data-mh-perms-card-name>{{ $card->title }}</span>
        </{{ $heading }}>
        <span class="mh-perms__band-actions">
            <span class="mh-perms__no-match" data-mh-perms-no-match hidden>No match</span>
            @if ($shown->mode->sets() && $card->rows !== [])
                <span class="mh-perms__links" data-mh-perms-links hidden>
                    <x-button variant="link" small :of="'of '.($card->title)" :testid="($shown->id).'CardAll-'.($card->area)" class="mh-perms__link" type="button" data-mh-perms-card-set="all">All</x-button>
                    <x-button variant="link" small :of="'of '.($card->title)" :testid="($shown->id).'CardNone-'.($card->area)" class="mh-perms__link" type="button" data-mh-perms-card-set="none">None</x-button>
                    <small class="mh-perms__narrowed" data-mh-perms-narrowed hidden>{{ \App\Support\Admin\Permissions\PermissionsShown::NARROWED }}</small>
                </span>
            @endif
            @if ($card->rows !== [])
                <span class="badge mh-perms__count" id="{{ $countId }}" data-mh-perms-count data-mh-perms-total="{{ $card->total() }}" data-testid="{{ $shown->id }}Count-{{ $card->area }}">{{ $shown->countLine($card) }}</span>
            @endif
        </span>
    </div>
    <div class="mh-perms__card-body" id="{{ $bodyId }}" data-mh-perms-card-body>
        @if ($card->rows !== [])
            <div class="mh-perms__heads" aria-hidden="true">
                <span class="mh-perms__head-name">Name</span>
                @foreach (\App\Support\Admin\Permissions\PermissionGrid::COLUMNS as $word)
                    <span class="mh-perms__head">{{ $word }}</span>
                @endforeach
            </div>
        @endif
        @foreach ($card->rows as $row)
            <x-feature::permissions.permissions.row :shown="$shown" :row="$row" />
            @if ($row->builtIn !== null)
                <x-feature::permissions.permissions.built-in :shown="$shown" :block="$row->builtIn" />
            @endif
        @endforeach
        @foreach ($card->blocks as $block)
            <x-feature::permissions.permissions.built-in :shown="$shown" :block="$block" :apart="true" :level="$level + 1" />
        @endforeach
        @if ($card->also !== [])
            <div class="mh-perms__also" data-mh-perms-also data-testid="{{ $shown->id }}Also-{{ $card->area }}">
                <{{ $under }} class="mh-perms__also-title">Also</{{ $under }}>
                <ul class="mh-perms__singles">
                    @foreach ($card->also as $permission)
                        <x-feature::permissions.permissions.single :shown="$shown" :permission="$permission" />
                    @endforeach
                </ul>
            </div>
        @endif
    </div>
</div>
