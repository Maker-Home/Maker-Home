{{--
    The choice of a pricing level for each person being registered, inside a form of the member's side or the
    nonmember's side (docs/design.md EVT-43, App\Support\Sessions\PricingLevelChoices), drawn only where the session
    offers several levels: one group of radio buttons for each person, by their key, each option the level's
    name, its line of description and what the person pays, a level sold out drawn disabled and marked "Sold
    out", never left out. A group starts on what the last press chose, or on the first level not sold out.
    $session is the session as readSession answered it; $people each person's key and the words that name them
    ("Me" for the person who registers), in the order they are seated; $idPrefix keeps the ids apart where
    the page draws it twice. It draws through the kit's choices, each a real radio button, so it works with
    script off.
--}}
@use('App\Support\Sessions\PricingLevelChoices')
@php
    $levelOptions = PricingLevelChoices::options($session);
    $levelOld = old(PricingLevelChoices::OF_FIELD);
    $levelPrefix = $idPrefix ?? 'eventLevel';
@endphp
@if ($levelOptions !== [])
    @foreach ($people as $levelPlace => $levelPerson)
        @php
            [$levelKey, $levelWho] = $levelPerson;
            $levelName = $levelPerson[2] ?? PricingLevelChoices::OF_FIELD.'['.$levelKey.']';
            $levelSent = isset($levelPerson[2]) ? old(str_replace(['[', ']'], ['.', ''], $levelPerson[2])) : null;
            $levelChosen = isset($levelPerson[2]) ? PricingLevelChoices::chosenFor($session, ['one' => $levelSent], ['one'])[0] ?? null : (PricingLevelChoices::chosenFor($session, $levelOld, [$levelKey])[0] ?? null);
        @endphp
        @php
            $levelChoices = [];
            $levelHints = [];
            $levelOut = [];
            foreach ($levelOptions as $levelOption) {
                $levelChoices[$levelOption['id']] = $levelOption['name'].($levelOption['price'] !== null ? ' · '.$levelOption['price'] : '');
                $levelHint = trim(($levelOption['soldOut'] ? PricingLevelChoices::SOLD_OUT.'.' : '').' '.($levelOption['description'] ?? ''));
                if ($levelHint !== '') {
                    $levelHints[$levelOption['id']] = $levelHint;
                }
                if ($levelOption['soldOut']) {
                    $levelOut[] = $levelOption['id'];
                }
            }
        @endphp
        <x-choices class="mb-3" data-testid="eventLevelChoice" :name="$levelName" :id="$levelPrefix.$levelPlace"
                   :label="count($people) > 1 ? 'Option for '.$levelWho : 'Option'" :choices="$levelChoices"
                   :value="in_array($levelChosen, $levelOut, true) ? null : $levelChosen" :disabled-choices="$levelOut" :hints="$levelHints" />
    @endforeach
@endif
