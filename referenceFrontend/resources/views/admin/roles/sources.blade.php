{{--
    Where a person holds one permission from (PRM-8): each role that gives it, a link to the role's page,
    then each certification that gives it now, with until when the holding counts and, where it gives it
    within a limit, that limit (App\Support\Admin\Roles\PowerWords). Included with $roles and
    $certifications, as listPersonPermissions and listPermissionHolders answer them.
--}}
@use('App\Support\Admin\Roles\PowerWords')
@foreach ($roles as $role)
    <a href="{{ route('admin.roles.show', ['roleId' => $role->id]) }}">{{ $role->name }}</a>@if (! $loop->last || $certifications !== []), @endif
@endforeach
@foreach ($certifications as $certification)
    @php($limit = PowerWords::givenWithin($certification->within))
    <span data-testid="sourceCertification">{{ PowerWords::certificationSource($certification->name, $certification->countsUntil) }}{{ $limit === '' ? '' : ', '.$limit }}</span>@if (! $loop->last), @endif
@endforeach
