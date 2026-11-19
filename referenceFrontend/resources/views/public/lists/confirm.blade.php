{{--
    The page the link in a sign-up's email opens (App\Http\Controllers\Public\Lists\ShowListConfirmation):
    one button that confirms the sign-up. Once confirmed, the sentence that names the list, and no button.
    Where this browser holds no token for the sign-up ($held), it says to open the link from the email
    again. A refusal of the press is drawn above the button in the API's words.
--}}
@use('App\Http\Controllers\Public\Lists\ShowListConfirmation')
<x-layouts.public :title="ShowListConfirmation::TITLE" width="reading">
    <x-page-header :title="ShowListConfirmation::TITLE" />
    <x-card title="Your sign-up" id="listConfirmTitle" testid="listConfirmation">
        @if ($faults->done !== null)
            <p class="mb-0" role="status" data-testid="done">{{ $faults->done }}</p>
        @else
            @if ($faults->refusalFor(ShowListConfirmation::FORM) !== null)
                <x-refusal :refusal="$faults->refusalFor(ShowListConfirmation::FORM)" />
            @endif
            @if (! $held)
                <p class="mb-0" data-testid="listConfirmOpenAgain">This page needs the link from the email we sent you. Open that link again.</p>
            @else
                <p>Someone asked for this email address to get one of our mailing lists. If that was you, confirm it here. If not, do nothing and no list is sent.</p>
                <form method="post" action="{{ route('lists.confirm', ['requestId' => $requestId], false) }}" data-testid="listConfirmForm" data-mh-page>
                    @csrf
                    <button type="submit" class="btn btn-primary">Confirm my sign-up</button>
                </form>
            @endif
        @endif
    </x-card>
</x-layouts.public>
