{{--
    One program's card on the member's page of classes ($card, App\Support\Portal\ProgramCard, EVT-17,
    POR-8), as the catalog's groups draw it (public.classes.groups): one link to the program's page, opened in
    the modal, whose presses redraw the catalog (ShowClasses::CATALOG). At the top the mark, the name and who
    can come as small plain marks; at the foot the one line with its dot and the one button, which is part of
    the link, so the card has one place to press. $lazy, which the groups pass, is not used: the card draws no
    picture.
--}}
@use('App\Enums\CalendarTone')
<a class="card card-link text-reset text-decoration-none" href="{{ $card->href }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Portal\Classes\ShowClasses::CATALOG }}" data-testid="program">
    <span class="card-body d-flex flex-column align-items-start gap-2">
        <span class="{{ CalendarTone::Teaching->classes() }}">{{ $card->mark }}</span>
        <span class="fw-bold" data-testid="programName">{{ $card->name }}</span>
        @if ($card->who !== [])
            <span class="d-flex flex-wrap gap-1">
                @foreach ($card->who as $who)
                    <span class="{{ CalendarTone::Plain->classes() }}">{{ $who }}</span>
                @endforeach
            </span>
        @endif
        <span class="d-flex flex-wrap justify-content-between align-items-center gap-2 w-100 mt-auto">
            <span class="{{ $card->dot->classes() }}" data-testid="programLine">{{ $card->line }}</span>
            <span @class(['btn', 'btn-sm', 'btn-primary' => $card->actionLeads, 'btn-outline-secondary' => ! $card->actionLeads])>{{ $card->action }}</span>
        </span>
    </span>
</a>
