{{--
    One group's built-in permissions (<x-feature::permissions.permissions>), drawn in the muted color under the group's last row,
    or at the foot of its card under the group's title where the group has no row (`apart`). Headed "Built
    in", one line for each holder: who, then what they may do in the built-in permissions' own words, with a
    dot between, holders of exactly the same things named together. Nothing in it is a tick box and nothing
    opens or changes anything. It shows only while Advanced is open, by a style rule, and never under Given
    only. Each line's text is what the search reads. `shown` is what the component draws, `block` the block,
    `level` the heading level of the group's title, one under the card's.
--}}
@props(['shown', 'block', 'apart' => false, 'level' => 4])
<div @class(['mh-perms__built-in', 'mh-perms__built-in-shown', 'mh-perms__built-in--apart' => $apart]) data-mh-perms-built-in data-testid="{{ $shown->id }}BuiltIn-{{ $block->group }}">
    @if ($apart)
        <h{{ $level }} class="mh-perms__built-in-group">{{ $block->title }}</h{{ $level }}>
    @endif
    <p class="mh-perms__built-in-title">Built in</p>
    <ul class="mh-perms__built-in-lines">
        @foreach ($block->lines as $line)
            <li class="mh-perms__built-in-line" data-mh-perms-built-in-line data-mh-perms-search="{{ $line->text() }}"><span class="mh-perms__holders">{{ implode(' · ', $line->holders) }}:</span> {{ implode(' · ', $line->words) }}</li>
        @endforeach
    </ul>
</div>
