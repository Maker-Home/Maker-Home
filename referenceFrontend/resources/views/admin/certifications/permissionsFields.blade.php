{{--
    What a certification gives, on its page (admin.certifications.show, CERT-2, PRM-3, PRM-5, PRM-7): what it
    opens and what requires it, as the read names them, then what it carries as a group of the page's form,
    Within (<x-choices>) above the permissions component (<x-feature::permissions.permissions>). While the
    reach is its area or its program, a permission that can't be limited to that type is drawn disabled, and
    All permissions always is, since a certification can't carry it. The reach and the permissions as drawn
    stand hidden beside them (App\Support\Admin\CertificationPermissionsForm), so a Save sends the group only
    where it changed, and leads then to the review. $grid is the catalogue, null when the catalogue was
    not read, and the line then says what it carries in words; $gridRefused is the catalogue's refusal, drawn in the server's
    words; $open['grid'] says whether the group is open, which the page closes for anyone who may not set what
    it carries; $typed says the form comes back with what was typed; $certification is null on a new
    certification's page, which carries nothing, everywhere, and says nothing of a review; $teaches is the
    programs whose instructors hold it, as the list of programs kept to it gives them, empty where none is read.
--}}
@use('App\Support\Admin\CertificationPermissionsForm')
@use('App\Support\Admin\Roles\PowerWords')
@use('App\Support\Admin\Roles\RoleForm')
@php
    $heldWithin = $certification?->permissionsWithin;
    $heldPermissions = $certification === null ? [] : $certification->permissions;
    $storedWithin = $heldWithin instanceof \App\ApiClient\GrantedWithin ? $heldWithin->value : ($heldWithin ?? 'everywhere');
    $sentBack = $typed && old(CertificationPermissionsForm::WITHIN_DRAWN) !== null;
    $within = $sentBack ? (string) old(CertificationPermissionsForm::WITHIN, $storedWithin) : $storedWithin;
    $given = $sentBack ? array_values(array_filter((array) old(RoleForm::PERMISSIONS, []), is_string(...))) : $heldPermissions;
    $carries = $heldPermissions !== [];
    $line = $grid !== null || ! $carries
        ? ($grid === null ? 'Permissions: none.' : PowerWords::certification($grid, CertificationPermissionsForm::carried($grid, $heldPermissions, $heldWithin), $heldWithin))
        : 'Permissions: '.PowerWords::permissions($heldPermissions, []).', '.PowerWords::within($heldWithin).'.';
    $opens = [];
    foreach ($certification?->requiredBy?->tools ?? [] as $tool) {
        $opens[] = $tool->name;
    }
    foreach ($certification?->requiredBy?->areas ?? [] as $area) {
        $opens[] = $area->name;
    }
@endphp
<div data-testid="certificationGives">
    @if ($opens !== [])
        <p data-testid="certificationOpens">Opens: {{ implode(', ', $opens) }}.</p>
    @endif
    @if (($certification?->requiredBy?->programs ?? []) !== [])
        <p data-testid="certificationNeededFirstFor">Needed first for: @foreach ($certification->requiredBy->programs as $program)<a href="{{ route('admin.programs.show', ['programId' => $program->id]) }}">{{ $program->name }}</a>{{ $loop->last ? '' : ', ' }}@endforeach.</p>
    @endif
    @if (($teaches ?? []) !== [])
        <p data-testid="certificationLetsYouTeach">Lets you teach: @foreach ($teaches as $program)<a href="{{ route('admin.programs.show', ['programId' => $program->id]) }}">{{ $program->name }}</a>{{ $loop->last ? '' : ', ' }}@endforeach.</p>
    @endif
    <p data-testid="certificationPermissions">{{ $line }}</p>
    @if ($gridRefused !== null)
        <x-refusal :refusal="$gridRefused" />
    @endif
    @if ($grid !== null)
        @if (! $open['grid'] && $certification?->retiredAt === null)
            <div class="form-hint mb-3" data-testid="certificationPermissionsNoPermission">{{ \App\Support\Kit\NoPermission::WORDS }} Only a system admin changes what it carries.</div>
        @endif
        <input type="hidden" name="{{ CertificationPermissionsForm::WITHIN_DRAWN }}" value="{{ $storedWithin }}">
        {{-- What the grid draws ticked and can send: those its reach carries, so one it draws withheld is no change. --}}
        @foreach (CertificationPermissionsForm::carried($grid, $heldPermissions, $heldWithin) as $permission)
            <input type="hidden" name="{{ CertificationPermissionsForm::PERMISSIONS_DRAWN }}[]" value="{{ $permission }}">
        @endforeach
        <x-choices :name="CertificationPermissionsForm::WITHIN" id="certificationWithin" label="Within" :choices="['everywhere' => 'Everywhere', 'area' => 'Its area', 'program' => 'Its program']" :value="$within" class="mb-1" :form="$form" :faults="$faults" :field="CertificationPermissionsForm::WITHIN" />
        <div class="form-hint mb-3">Its area is the area it belongs to. Its program is each program whose instructors hold it. Whoever holds it while it counts can do what is set here.</div>
        <x-feature::permissions.permissions :grid="$grid" id="certificationPermissionsGrid" :given="$given" :limited-to="CertificationPermissionsForm::limitedTo($within)" :advanced="true" :name="RoleForm::PERMISSIONS" testid="certificationPermissionsGrid" class="mb-3" />
        @if ($open['grid'] && $certification !== null)
            <p class="form-hint" data-testid="certificationPermissionsReviewed">Save shows what will change for the people who hold it before anything is saved.</p>
        @endif
    @endif
    @if ($carries)
        <p class="text-secondary mb-0" data-testid="certificationGrantedBy">Who may grant it: people who hold these permissions by a role.</p>
    @endif
</div>
