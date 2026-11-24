{{--
    The permissions' toolbar (<x-permissions>), which stays at the top: "Search permissions", the switch
    "Given only" where the screen shows what is given, "Expand all", and last, where the screen shows it,
    "Advanced", a disclosure closed each time the page opens and remembered nowhere. The search, the switch
    and Expand all work by script alone, so they are drawn hidden and public/assets/permissions.js shows
    them; Advanced is the page's own element and opens without script. Open, a line under the toolbar says
    what the grey blocks are, shown by a style rule as the blocks are. `shown` is what the component draws.
--}}
@props(['shown'])
<div class="mh-perms__toolbar" data-testid="{{ $shown->id }}Toolbar">
    <div class="mh-perms__tools" data-mh-perms-tools hidden>
        <input type="search" class="form-control mh-perms__search" placeholder="Search permissions" aria-label="Search permissions" autocomplete="off" data-mh-perms-search-box data-testid="{{ $shown->id }}Search">
        @if ($shown->mode->showsGiven())
            <label class="form-check form-switch mh-perms__switch">
                <input type="checkbox" class="form-check-input" role="switch" data-mh-perms-given-only data-testid="{{ $shown->id }}GivenOnly">
                <span class="form-check-label">Given only</span>
            </label>
        @endif
        <button type="button" class="btn btn-ghost-secondary btn-sm" aria-pressed="false" data-mh-perms-expand data-testid="{{ $shown->id }}Expand">Expand all</button>
    </div>
    @if ($shown->advanced)
        <details class="mh-perms__advanced" data-mh-perms-advanced data-testid="{{ $shown->id }}Advanced">
            <summary class="mh-perms__advanced-summary"><span data-mh-perms-advanced-label>Advanced</span></summary>
        </details>
    @endif
</div>
@if ($shown->advanced)
    <p class="mh-perms__advanced-line mh-perms__built-in-shown" data-testid="{{ $shown->id }}AdvancedLine">Built-in permissions are shown in grey under each group. The system decides them, they apply to everyone, and they can't be changed here. An operation's own rules still apply.</p>
@endif
