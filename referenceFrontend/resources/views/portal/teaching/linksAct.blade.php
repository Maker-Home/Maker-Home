{{--
    Links, in the This session section of the class's options (App\Http\Controllers\Portal\Teaching\ShowClassOptions):
    a link that opens the form of the class's own links in the same dialog
    (App\Http\Controllers\Portal\Teaching\ShowSessionLinks), whose save closes it and redraws the card, the head
    where the links are shown after the program's documents among it (ShowTeachingCard::LINKS). $linksAct is the
    act, or null where the class is canceled. Drawn disabled with the kit's sentence where the class's own answer
    says the person may not set its links now.
--}}
@if ($linksAct !== null)
    <div data-testid="linksAct">
        <x-permitted-action :when="$linksAct['allowed']" :label="\App\Http\Controllers\Portal\Teaching\ShowSessionLinks::TITLE" testid="classLinks" class="w-100">
            <x-button class="w-100" :href="$linksAct['address']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::LINKS" testid="classLinks">{{ \App\Http\Controllers\Portal\Teaching\ShowSessionLinks::TITLE }}</x-button>
        </x-permitted-action>
    </div>
@endif
