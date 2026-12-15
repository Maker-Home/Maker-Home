{{--
    Note, among a session's card's rare acts in its foot (App\Http\Controllers\Portal\Teaching\ShowTeachingCard),
    beside Links: a link that opens the form of the session's note in the modal
    (App\Http\Controllers\Portal\Teaching\ShowSessionNote), whose save redraws the card's head, where the note is
    shown, and the foot (ShowTeachingCard::LINKS). $noteAct is the act, or null where the session is canceled.
    Drawn disabled with the kit's sentence where the person may not change the session's note.
--}}
@if (($noteAct ?? null) !== null)
    <div class="mh-teach__asks" data-testid="noteAct">
        <x-permitted-action :when="$noteAct['allowed']" :label="\App\Http\Controllers\Portal\Teaching\ShowSessionNote::TITLE" testid="sessionNote" small>
            <x-button small :href="$noteAct['address']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::LINKS" testid="sessionNote">{{ \App\Http\Controllers\Portal\Teaching\ShowSessionNote::TITLE }}</x-button>
        </x-permitted-action>
    </div>
@endif
