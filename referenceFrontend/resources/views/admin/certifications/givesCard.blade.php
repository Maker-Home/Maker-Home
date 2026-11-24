{{--
    The card "What this certification gives" on a certification's page (App\Http\Controllers\Admin\
    Certifications\ShowCertification, docs/design.md CERT-2, PRM-3, PRM-5, PRM-7): what it opens, the tools
    and the areas that require it as the read names them, where there are any; the courses that require it
    first, and the course its instructors teach, each a link to the course's page, where the read names
    any (instructorCourses is answered only to a reader of every course); then what it carries, each area
    with its count and where they reach (App\Support\Admin\Roles\PowerWords), or "Permissions: none.", and
    under it the permissions component, read only and with no Advanced ($grid, null where the catalogue
    was not read, when the line says only how many it carries); and, where it carries something, who may
    grant it. Edit permissions opens the form of what it carries in a modal
    over the page, whose save redraws this card with the page's head (ShowCertification::PERMISSIONS_SAVED); it is drawn disabled, with the
    kit's sentence, for anyone who does not hold the global admin permission ($mayEditPermissions), and not
    drawn for a deleted certification.
--}}
@use('App\Support\Admin\Roles\PowerWords')
@php
    $carries = $certification->permissions !== [];
    $line = $grid !== null || ! $carries
        ? ($grid === null ? 'Permissions: none.' : PowerWords::certification($grid, \App\Support\Admin\CertificationPermissionsForm::carried($grid, $certification->permissions, $certification->permissionsWithin), $certification->permissionsWithin))
        : 'Permissions: '.PowerWords::permissions($certification->permissions, []).', '.PowerWords::within($certification->permissionsWithin).'.';
    $opens = [];
    foreach ($certification->requiredBy?->tools ?? [] as $tool) {
        $opens[] = $tool->name;
    }
    foreach ($certification->requiredBy?->areas ?? [] as $area) {
        $opens[] = $area->name;
    }
@endphp
<section id="certificationGivesCard" data-mh-part class="card" aria-labelledby="certificationGivesTitle" data-testid="certificationGives">
    <div class="card-header">
        <h2 class="card-title" id="certificationGivesTitle">What this certification gives</h2>
        @if ($certification->retiredAt === null)
            <div class="card-actions">
                <x-permitted-action operation="setCertificationPermissions" label="Edit permissions" testid="editCertificationPermissions">
                    <a class="btn btn-outline-primary" href="{{ route('admin.certifications.permissions', ['certificationId' => $certification->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Certifications\ShowCertification::PERMISSIONS_SAVED }}" data-testid="editCertificationPermissions">Edit permissions</a>
                </x-permitted-action>
            </div>
        @endif
    </div>
    <div class="card-body">
        @if ($opens !== [])
            <p data-testid="certificationOpens">Opens: {{ implode(', ', $opens) }}.</p>
        @endif
        @if (($certification->requiredBy?->courses ?? []) !== [])
            <p data-testid="certificationNeededFirstFor">Needed first for: @foreach ($certification->requiredBy->courses as $course)<a href="{{ route('admin.courses.show', ['courseId' => $course->id]) }}">{{ $course->name }}</a>{{ $loop->last ? '' : ', ' }}@endforeach.</p>
        @endif
        @if (($certification->instructorCourses ?? []) !== [])
            <p data-testid="certificationLetsYouTeach">Lets you teach: @foreach ($certification->instructorCourses as $course)<a href="{{ route('admin.courses.show', ['courseId' => $course->id]) }}">{{ $course->name }}</a>{{ $loop->last ? '' : ', ' }}@endforeach.</p>
        @endif
        <p @class(['mb-0' => ! $carries]) data-testid="certificationPermissions">{{ $line }}</p>
        @if ($grid !== null && $carries)
            <x-permissions :grid="$grid" id="certificationGives" :mode="\App\Support\Admin\Permissions\PermissionsMode::Held" :given="\App\Support\Admin\CertificationPermissionsForm::carried($grid, $certification->permissions, $certification->permissionsWithin)" testid="certificationGivesPermissions" class="mb-3" />
        @endif
        @if ($carries)
            <p class="text-secondary mb-0" data-testid="certificationGrantedBy">Who may grant it: people who hold these permissions by a role.</p>
        @endif
    </div>
</section>
