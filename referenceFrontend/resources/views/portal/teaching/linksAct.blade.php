{{--
    Links, among a class's card's rare acts in its foot (App\Http\Controllers\Portal\Teaching\ShowTeachingCard):
    a link that opens the form of the class's own links in the modal
    (App\Http\Controllers\Portal\Teaching\ShowSessionLinks), whose save redraws the card's head, where the
    links are shown after the program's documents, and the foot (ShowTeachingCard::LINKS). $linksAct is the
    act, or null where the class is canceled. Drawn disabled with
    the kit's sentence where the class's own answer says the person may not set its links now.
--}}
@if ($linksAct !== null)
    <div class="mh-teach__asks" data-testid="linksAct">
        <x-permitted-action :when="$linksAct['allowed']" :label="\App\Http\Controllers\Portal\Teaching\ShowSessionLinks::TITLE" testid="classLinks" small>
            <x-button small :href="$linksAct['address']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::LINKS" testid="classLinks">{{ \App\Http\Controllers\Portal\Teaching\ShowSessionLinks::TITLE }}</x-button>
        </x-permitted-action>
    </div>
@endif
