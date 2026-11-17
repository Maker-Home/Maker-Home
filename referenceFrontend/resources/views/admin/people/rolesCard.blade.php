{{--
    The Roles card of a person's page (ADM-2): each role the person holds now, which the person's
    record carries ($person->roles, null where the caller may not see them, which draws no card), with when
    it was given and when it ends. Manage roles leads to the person's roles page.
--}}
@if ($person->roles !== null)
    <section class="card" aria-labelledby="rolesTitle" data-testid="roles">
        <div class="card-header">
            <h2 class="card-title" id="rolesTitle">Roles</h2>
            <div class="card-actions"><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.roles.person', ['personId' => $person->id]) }}">Manage roles</a></div>
        </div>
        @if ($person->roles === [])
            <x-empty testid="noRoles">No role.</x-empty>
        @else
            <ul class="list-group list-group-flush">
                @foreach ($person->roles as $given)
                    <li class="list-group-item">
                        <div>{{ $given->role->name }}</div>
                        <div class="text-secondary small">
                            Given <x-moment :at="$given->givenAt" />@if ($given->endsAt !== null), ends <x-moment :at="$given->endsAt" />@endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif
