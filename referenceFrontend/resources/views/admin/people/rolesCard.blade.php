{{--
    The card What they can do on a person's page (ADM-2, PRM-8, CERT-2): one line for each source of the
    person's powers, as $powers gives them (App\Services\Admin\PersonPowers): each role they hold now,
    which the person's record carries ($person->roles, null where the caller may not see them, which draws
    no card), with when it was given and when it ends, and each certification they hold that counts now
    and carries permissions, with until when it counts; each with its powers in words and when it was last
    used. Manage roles leads to the person's roles page.
--}}
@if ($person->roles !== null)
    <section class="card" aria-labelledby="rolesTitle" data-testid="roles">
        <div class="card-header">
            <h2 class="card-title" id="rolesTitle">What they can do</h2>
            <div class="card-actions"><a class="btn btn-outline-primary btn-sm" href="{{ route('admin.roles.person', ['personId' => $person->id]) }}">Manage roles</a></div>
        </div>
        @if ($powers === [])
            <x-empty testid="noRoles">No role, and no certification that carries permissions.</x-empty>
        @else
            <ul class="list-group list-group-flush">
                @foreach ($powers as $line)
                    <li class="list-group-item" data-testid="powerSource">
                        <div>{{ $line['title'] }}</div>
                        @if ($line['powers'] !== '')
                            <div class="small" data-testid="powerWords">{{ $line['powers'] }}</div>
                        @endif
                        <div class="text-secondary small">
                            @if ($line['given'] !== null)
                                Given <x-moment :at="$line['given']->givenAt" />@if ($line['given']->endsAt !== null), ends <x-moment :at="$line['given']->endsAt" />@endif.
                            @endif
                            @if ($line['lastUsedAt'] !== null)
                                Last used <x-moment :at="$line['lastUsedAt']" />
                            @else
                                Never used
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif
