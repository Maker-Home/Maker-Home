{{--
    The History card of the Activity section of a person's page (ADM-2, AUD-7), under the Activity card: two links to the trail's screen, the changes made to
    this person and the changes this person made, each drawn disabled for a caller who may not read the
    audit trail (listAuditTransactions). The trail is
    read on that screen, when it is opened, so the page reads no entry of it (R582).
--}}
<section class="card" aria-labelledby="historyTitle" data-testid="history">
        <div class="card-header"><h2 class="card-title" id="historyTitle">History</h2></div>
        <div class="list-group list-group-flush">
            <x-permitted-action operation="listAuditTransactions" label="Changes to this person" testid="changesToPerson" class="list-group-item text-start"><a class="list-group-item list-group-item-action" href="{{ route('admin.audit', ['aboutPersonId' => $person->id]) }}" data-testid="changesToPerson">Changes to this person</a></x-permitted-action>
            <x-permitted-action operation="listAuditTransactions" label="Changes by this person" testid="changesByPerson" class="list-group-item text-start"><a class="list-group-item list-group-item-action" href="{{ route('admin.audit', ['actorPersonId' => $person->id]) }}" data-testid="changesByPerson">Changes by this person</a></x-permitted-action>
        </div>
    </section>
