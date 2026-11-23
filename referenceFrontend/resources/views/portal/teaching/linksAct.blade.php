{{--
    Links, among a class's card's rare acts in its foot (App\Http\Controllers\Portal\Teaching\ShowTeachingCard):
    a link that opens the form of the class's own links in the modal
    (App\Http\Controllers\Portal\Teaching\ShowClassLinks), whose save redraws the card's head, where the
    links are shown after the course's documents, and the foot (ShowTeachingCard::LINKS). $linksAct is the
    act, or null where the class is canceled, and on the practice class, which has none. Drawn disabled with
    the kit's sentence where the class's own answer says the person may not set its links now.
--}}
@if ($linksAct !== null)
    <div class="mh-teach__asks" data-testid="linksAct">
        <x-permitted-action :when="$linksAct['allowed']" :label="\App\Http\Controllers\Portal\Teaching\ShowClassLinks::TITLE" testid="classLinks" small>
            <a class="btn btn-sm btn-outline-secondary" href="{{ $linksAct['address'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::LINKS }}" data-testid="classLinks">{{ \App\Http\Controllers\Portal\Teaching\ShowClassLinks::TITLE }}</a>
        </x-permitted-action>
    </div>
@endif
