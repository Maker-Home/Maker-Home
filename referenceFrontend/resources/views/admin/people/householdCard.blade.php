{{--
    The Household card of a person's page (ADM-2): the household the person is in, which the person's
    record carries ($person->household, null where they are in none or the caller may not see it, which draws
    no card): who pays, the plan, and the people in it, each a link where the signed-in person may open
    that person's page, else the name alone.
--}}
@if ($person->household !== null)
    <section class="card" aria-labelledby="householdTitle" data-testid="household">
        <div class="card-header"><h2 class="card-title" id="householdTitle">Household</h2></div>
        <div class="card-body">
            <dl class="mb-0">
                <dt>Payer</dt>
                <dd>@if ($currentPerson->mayOpenPerson($person->household->payer->id))<a href="{{ route('admin.people.show', ['personId' => $person->household->payer->id]) }}">{{ $person->household->payer->name }}</a>@else{{ $person->household->payer->name }}@endif</dd>
                <dt>Plan</dt>
                <dd>{{ $person->household->plan?->name ?? '—' }}</dd>
                <dt>People</dt>
                <dd class="mb-0">
                    <ul class="list-unstyled mb-0">
                        @foreach ($person->household->people as $member)
                            <li>@if ($currentPerson->mayOpenPerson($member->id))<a href="{{ route('admin.people.show', ['personId' => $member->id]) }}">{{ $member->name }}</a>@else{{ $member->name }}@endif</li>
                        @endforeach
                    </ul>
                </dd>
            </dl>
        </div>
    </section>
@endif
