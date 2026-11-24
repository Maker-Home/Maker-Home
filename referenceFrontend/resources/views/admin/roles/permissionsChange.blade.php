{{--
    What a change of permissions gains and loses, as the step before a role's or a certification's change is
    saved lists it (docs/design.md PRM-7): "Gained" and "Lost", each grouped by area, then by row, then by
    single permission in the catalogue's words (App\Support\Admin\Permissions\PermissionGrid::grouped),
    with what is on no row under its area. "No change." where nothing is gained or lost. Included with
    $grid, $gained and $lost, each a list of keys.
--}}
@php($groups = ['Gained' => ['keys' => $gained, 'testid' => 'permissionsGained'], 'Lost' => ['keys' => $lost, 'testid' => 'permissionsLost']])
@if ($gained === [] && $lost === [])
    <p class="mb-0" data-testid="permissionsUnchanged">No change.</p>
@else
    @foreach ($groups as $heading => $group)
        @continue($group['keys'] === [])
        <section class="mb-3" data-testid="{{ $group['testid'] }}">
            <h3 class="h4">{{ $heading }}</h3>
            @foreach ($grid->grouped($group['keys']) as $area)
                <h4 class="h5 text-uppercase text-secondary mb-1" data-testid="{{ $group['testid'] }}Area-{{ $area['area'] }}">{{ $area['title'] }}</h4>
                <ul class="mb-2">
                    @foreach ($area['rows'] as $row)
                        <li data-testid="{{ $group['testid'] }}Row-{{ $row['row']->name }}">{{ $row['row']->title }}:
                            {{ implode(', ', array_map(static fn ($permission): string => $permission->words, $row['permissions'])) }}</li>
                    @endforeach
                    @foreach ($area['apart'] as $permission)
                        <li data-testid="{{ $group['testid'] }}Single">{{ $permission->words }}</li>
                    @endforeach
                </ul>
            @endforeach
        </section>
    @endforeach
@endif
