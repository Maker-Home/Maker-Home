{{--
    All permissions (<x-feature::permissions.permissions>), one tick above the cards: the catalogue's words and sentence for the
    one permission of no resource. On a form it is a tick box sent as any single permission is; while it is
    ticked every card reads All and its cells and ticks are drawn ticked and disabled
    (public/assets/permissions.js). On a certification, or for a maker who lacks it, it is drawn disabled
    with its words. Read only it is a mark. `shown` is what the component draws, `permission` All permissions.
--}}
@props(['shown', 'permission'])
@php
    $withheld = $shown->allWithheld();
    $boxId = $shown->singleId($permission);
@endphp
<div class="mh-perms__all" data-testid="{{ $shown->id }}All">
    @if ($shown->mode->sets())
        <input type="checkbox" class="form-check-input" id="{{ $boxId }}" name="{{ $shown->name }}[]" value="{{ $permission->key }}" data-mh-perms-all @checked($shown->allGiven()) @disabled($withheld !== null) @if ($withheld !== null) aria-describedby="{{ $boxId }}-words" @endif>
        @if ($withheld !== null && $shown->allGiven())
            <input type="hidden" name="{{ $shown->name }}[]" value="{{ $permission->key }}">
        @endif
        <label class="mh-perms__all-words" for="{{ $boxId }}">{{ $permission->words }}</label>
    @else
        <span class="mh-perms__mark mh-perms__mark--{{ $shown->mode === \App\Support\Admin\Permissions\PermissionsMode::Catalogue ? 'neutral' : ($shown->allUnusable() ? 'unusable' : ($shown->allGiven() ? 'all' : 'none')) }}" role="img" aria-label="{{ $shown->markWords($shown->allGiven() ? \App\Support\Admin\Permissions\GrantCoverage::All : \App\Support\Admin\Permissions\GrantCoverage::None, $shown->allUnusable()) }}"></span>
        <span class="mh-perms__all-words">{{ $permission->words }}</span>
        @if ($shown->allUnusable() && $shown->aside($permission) !== null)
            <span class="mh-perms__aside" data-testid="{{ $shown->id }}AllAside">{{ $shown->aside($permission) }}</span>
        @endif
    @endif
    @if ($permission->sentence !== null)
        <small class="mh-perms__all-sentence">{{ $permission->sentence }}</small>
    @endif
    @if ($withheld !== null)
        <small class="mh-perms__withheld" id="{{ $boxId }}-words">{{ $withheld }}</small>
    @endif
</div>
