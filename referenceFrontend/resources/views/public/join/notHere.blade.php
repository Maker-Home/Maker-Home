{{--
    The page for a purchase this browser did not start, or that the server no longer has
    (App\Http\Controllers\Public\Join\JoiningPurchase::notHere): what is so, that nothing was charged
    unless a receipt came, and the way to start again.
--}}
<x-layouts.public title="Joining" width="reading">
    <x-page-header title="Joining" />
    <x-card title="This joining cannot be found here" id="notHereTitle" testid="joinNotHere">
        <p>Joining is finished in the browser it was started in, before its time runs out. If you were sent a receipt, you are a member already: look for the email with the link that sets up your sign-in.</p>
        <a class="btn btn-primary" href="{{ route('join', [], false) }}" data-testid="joinStartAgain">Start again</a>
    </x-card>
</x-layouts.public>
