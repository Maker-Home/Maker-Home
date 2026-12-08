{{--
    The one line above the head of an event's page for a person an instructor lets in with an event walk-in code
    (App\Http\Controllers\Public\Events\ShowEvent): until when they may register and pay, or, once they
    hold a registration, that they are on the roster. Nothing where no code is kept ($walkInLine null).
--}}
@if (($walkInLine ?? null) !== null)
    <x-alert tone="info" data-testid="eventWalkIn">{{ $walkInLine }}</x-alert>
@endif
