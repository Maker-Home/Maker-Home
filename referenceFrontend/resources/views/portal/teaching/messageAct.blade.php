{{--
    Message the class, in the People section of the class's options (App\Http\Controllers\Portal\Teaching\ShowClassOptions):
    a link that opens the form in the same dialog (App\Http\Controllers\Portal\Teaching\ShowSessionMessage), whose
    send closes it and redraws the card. $message is the act, or null where the class is canceled. Drawn disabled
    with the kit's sentence where the class's own answer says the person may not message its people now.
--}}
@if ($message !== null)
    <div data-testid="messageAct">
        <x-permitted-action :when="$message['allowed']" label="Message the class" testid="messageClass" class="w-100">
            <x-button variant="primary" class="w-100" :href="$message['address']" modal :target="\App\Http\Controllers\Portal\Teaching\ShowTeachingCard::FOOT" testid="messageClass">Message the class</x-button>
        </x-permitted-action>
    </div>
@endif
