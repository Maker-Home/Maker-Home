{{--
    The History card of a person's page (ADM-2, AUD-7), for a caller who may read the audit trail: two links
    to the trail's screen, the changes made to this person and the changes this person made. The trail is
    read on that screen, when it is opened, so the page reads no entry of it (R582).
--}}
@if ($may['system.audit.view'])
    <section class="card" aria-labelledby="historyTitle" data-testid="history">
        <div class="card-header"><h2 class="card-title" id="historyTitle">History</h2></div>
        <div class="list-group list-group-flush">
            <a class="list-group-item list-group-item-action" href="{{ route('admin.audit', ['aboutPersonId' => $person->id]) }}">Changes to this person</a>
            <a class="list-group-item list-group-item-action" href="{{ route('admin.audit', ['actorPersonId' => $person->id]) }}">Changes by this person</a>
        </div>
    </section>
@endif
