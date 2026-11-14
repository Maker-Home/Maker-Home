{{--
    The portal's home page (App\Http\Controllers\Portal\Home\ShowHome): the person's name, their standing
    in plain words, and the cards later packages add. The standing card carries the name and the sentence
    for the portal's own script, which keeps them on the phone for the offline page, with the moment they
    were read (POR-3); it carries them only when both were read.
--}}
@inject('slots', 'App\Support\Portal\PortalSlots')
<x-layouts.portal title="Home">
    <div class="page-header d-print-none">
        <h1 class="page-title" data-testid="greeting">{{ $person !== null ? 'Hello, '.$person->name : 'Your portal' }}</h1>
    </div>
    <div class="row row-cards">
        <div class="col-12">
            @if ($recordRefused !== null)
                <x-refusal :refusal="$recordRefused" />
            @else
                <section class="card" aria-labelledby="standingTitle" data-testid="standing"
                         @if ($standing !== null) data-mh-keep data-name="{{ $person?->name }}" data-standing="{{ $standing }}" @endif>
                    <div class="card-header"><h2 class="card-title" id="standingTitle">Your membership</h2></div>
                    <div class="card-body">
                        @if ($membershipsRefused !== null)
                            <x-refusal :refusal="$membershipsRefused" />
                        @else
                            <p @class(['mb-0' => $told === null]) data-testid="standingWords">{{ $standing }}</p>
                            @if ($told !== null)
                                <p class="mb-0 text-secondary">Plan: {{ $told->plan->name }}</p>
                            @endif
                        @endif
                    </div>
                </section>
            @endif
        </div>
        @foreach ($slots->cards() as $card)
            <div class="col-12">
                @include($card)
            </div>
        @endforeach
    </div>
</x-layouts.portal>
