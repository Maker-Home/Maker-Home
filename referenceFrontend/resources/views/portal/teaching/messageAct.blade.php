{{--
    Message the class, among a class's card's rare acts in its foot
    (App\Http\Controllers\Portal\Teaching\ShowTeachingCard): a link that opens the form in the modal
    (App\Http\Controllers\Portal\Teaching\ShowClassMessage), whose send redraws the foot. $message is the
    act, or null where the class is canceled, and on the practice class, which has none. Drawn disabled
    with the kit's sentence where the class's own answer says the person may not message its people now.
--}}
@if ($message !== null)
    <div class="mh-teach__asks" data-testid="messageAct">
        <x-permitted-action :when="$message['allowed']" label="Message the class" testid="messageClass" small>
            <a class="btn btn-sm btn-outline-secondary" href="{{ $message['address'] }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT }}" data-testid="messageClass">Message the class</a>
        </x-permitted-action>
    </div>
@endif
