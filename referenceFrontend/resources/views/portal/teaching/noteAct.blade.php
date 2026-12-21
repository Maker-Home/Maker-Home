{{--
    Note, in the This session section of the class's options (App\Http\Controllers\Portal\Teaching\ShowClassOptions),
    beside Links: a link that opens the form of the session's note in the same dialog
    (App\Http\Controllers\Portal\Teaching\ShowSessionNote), whose save closes it and redraws the card, the head
    where the note is shown among it (ShowTeachingCard::LINKS). $noteAct is the act, or null where the session is
    canceled. Drawn disabled with the kit's sentence where the person may not change the session's note.
--}}
@if (($noteAct ?? null) !== null)
    <div data-testid="noteAct">
        <x-permitted-action :when="$noteAct['allowed']" :label="\App\Http\Controllers\Portal\Teaching\ShowSessionNote::TITLE" testid="sessionNote" class="w-100">
            <x-button class="w-100" :href="$noteAct['address']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::LINKS" testid="sessionNote">{{ \App\Http\Controllers\Portal\Teaching\ShowSessionNote::TITLE }}</x-button>
        </x-permitted-action>
    </div>
@endif
