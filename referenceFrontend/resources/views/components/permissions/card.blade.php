{{--
    One area's card of the permissions (<x-permissions>): a disclosure that opens and closes by its band,
    drawn open. The band holds the area's title in small upper-case letters, on a form All and None, which
    give or take every permission of the card, its extra ticks among them, and the count of single
    permissions given, "65 of 71", or All while All permissions is given; and the words a search that leaves
    nothing says, "No match". All and None work by script alone, so they are drawn hidden. Then the heads of
    the four columns, the rows, each group's built-in block under its last row, the blocks of the groups
    with no row under their titles, and the list "Also". `shown` is what the component draws, `card` the card.
--}}
@props(['shown', 'card'])
<details class="mh-perms__card" open data-mh-perms-card data-testid="{{ $shown->id }}Card-{{ $card->area }}">
    <summary class="mh-perms__band">
        <span class="mh-perms__area">{{ $card->title }}</span>
        <span class="mh-perms__no-match" data-mh-perms-no-match hidden>No match</span>
        @if ($shown->mode->sets() && $card->rows !== [])
            <span class="mh-perms__links" data-mh-perms-links hidden>
                <button type="button" class="btn btn-link btn-sm mh-perms__link" data-mh-perms-card-set="all" data-testid="{{ $shown->id }}CardAll-{{ $card->area }}">All<span class="visually-hidden"> of {{ $card->title }}</span></button>
                <button type="button" class="btn btn-link btn-sm mh-perms__link" data-mh-perms-card-set="none" data-testid="{{ $shown->id }}CardNone-{{ $card->area }}">None<span class="visually-hidden"> of {{ $card->title }}</span></button>
                <small class="mh-perms__narrowed" data-mh-perms-narrowed hidden>{{ \App\Support\Admin\Permissions\PermissionsShown::NARROWED }}</small>
            </span>
        @endif
        @if ($card->rows !== [])
            <span class="badge mh-perms__count" data-mh-perms-count data-mh-perms-total="{{ $card->total() }}" data-testid="{{ $shown->id }}Count-{{ $card->area }}">{{ $shown->countLine($card) }}</span>
        @endif
    </summary>
    @if ($card->rows !== [])
        <div class="mh-perms__heads" aria-hidden="true">
            <span class="mh-perms__head-name">Name</span>
            @foreach (\App\Support\Admin\Permissions\PermissionGrid::COLUMNS as $word)
                <span class="mh-perms__head">{{ $word }}</span>
            @endforeach
        </div>
    @endif
    @foreach ($card->rows as $row)
        <x-permissions.row :shown="$shown" :row="$row" />
        @if ($row->builtIn !== null)
            <x-permissions.built-in :shown="$shown" :block="$row->builtIn" />
        @endif
    @endforeach
    @foreach ($card->blocks as $block)
        <x-permissions.built-in :shown="$shown" :block="$block" :apart="true" />
    @endforeach
    @if ($card->also !== [])
        <div class="mh-perms__also" data-mh-perms-also data-testid="{{ $shown->id }}Also-{{ $card->area }}">
            <h4 class="mh-perms__also-title">Also</h4>
            <ul class="mh-perms__singles">
                @foreach ($card->also as $permission)
                    <x-permissions.single :shown="$shown" :permission="$permission" />
                @endforeach
            </ul>
        </div>
    @endif
</details>
