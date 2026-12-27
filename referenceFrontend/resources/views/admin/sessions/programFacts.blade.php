{{--
    The card The program, beside the tab Session of a session's page and of New session (EVT-1,
    EVT-28): what every session of the program reads, read only, under its lead line "Every session of it
    reads these. Change them on the program.": the program's name, a link to its page, then Type and
    categories on one line, its description shortened to its first 160 characters as plain text, its picture
    drawn small where it has one (EVT-1: a session's forms show it), who can
    come, how people register, the price, the seats, the length, whether it asks agreements, its Store
    items where it lists any, and its documents and its links, each counted or "None", set on the program,
    whose page lists them; and Open the program, its form, drawn disabled with the kit's sentence for a
    person who may not change the program. $program is the program as readProgram answered it, or a
    ShownRefusal, drawn in its words. On a session's page ($session) the price, the seats, who can come and
    the agreements are the session's own read, which answers what it runs at: its program's while it stands,
    and the copies it keeps once over or canceled (EVT-1), with the levels sold out named under them, and
    under Agreements what it asks to be signed, by title, the first page of the session's include of them, and what it asks of a person who comes, in the
    server's words, each "Nothing" where it asks none and left out where the read does not give it; its
    documents and links are its program's as the session's read gives them (EVT-11, CNT-7). The
    price of one level is its member's, its nonmember's and its materials fee where there is one.
--}}
@use('App\ApiClient\Program')
@use('App\Http\Controllers\Admin\Programs\ProgramWords')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Api\ShownRefusal')
<x-card title="The program" id="sessionProgramFactsTitle" testid="programFacts" :level="3">
    @if ($program instanceof ShownRefusal)
        <x-refusal :refusal="$program" />
    @else
        @php
            // A session's own read answers what it runs at; New session has only its program's.
            $runs = $session ?? null;
            $levels = ProgramWords::offered($runs?->pricingLevels ?? $program->pricingLevels);
            $oneLevel = count($levels) <= 1 ? ($levels[0] ?? null) : null;
            $soldOut = array_values(array_filter($levels, static fn (\App\ApiClient\PricingLevel $level): bool => $level->soldOut === true));
            $text = trim(preg_replace('/\s+/', ' ', $program->descriptionText) ?? '');
            $shortened = mb_strlen($text) > 160 ? rtrim(mb_substr($text, 0, 160)).'…' : $text;
            $categories = $runs?->categories ?? $program->categories;
            $whoCanCome = $runs?->whoCanCome ?? $program->whoCanCome;
            $seats = $runs !== null ? $runs->seats?->limit : $program->seats;
            $agreementsAsked = $runs?->agreementsAsked ?? $program->agreementsAsked;
            $itemIds = $runs?->itemIds ?? $program->itemIds;
            $documentCount = count($runs !== null ? $runs->documents ?? [] : $program->documents);
            $linkCount = count($runs !== null ? $runs->programLinks ?? [] : $program->links ?? []);
            $typeLine = SessionWords::programType($runs?->type ?? $program->type).($categories === [] ? '' : ' · '.implode(', ', array_map(static fn ($category): string => $category->name, $categories)));
        @endphp
        <p class="form-hint mt-0" data-testid="programFactsLead">Every session of it reads these. Change them on the program.</p>
        <p class="mb-2"><a href="{{ route('admin.programs.show', ['programId' => $program->id]) }}" data-testid="programLink">{{ $program->name }}</a></p>
        <dl class="mb-3">
            <dt>Type and categories</dt><dd data-testid="programFactType">{{ $typeLine }}</dd>
            <dt>Description</dt><dd data-testid="programFactDescription">{{ $shortened === '' ? 'None' : $shortened }}</dd>
            @if ($program->picture !== null)
                <dt>Picture</dt><dd data-testid="programFactPicture"><x-picture size="thumb" :picture="$program->picture" :alt="$program->name" lazy testid="programPicture" /></dd>
            @endif
            <dt>Who can come</dt><dd data-testid="programFactWho">{{ SessionWords::whoCanCome($whoCanCome) }}</dd>
            <dt>Registration</dt><dd data-testid="programFactRegistration">{{ SessionWords::registration($program->registration) }}</dd>
            <dt>Price</dt><dd data-testid="programFactPrice">{{ count($levels) <= 1 ? ProgramWords::price($oneLevel?->memberPrice).' member · '.ProgramWords::price($oneLevel?->nonmemberPrice).' nonmember'.($oneLevel?->materialsFee !== null && $oneLevel->materialsFee->amount > 0 ? ' · '.ProgramWords::fee($oneLevel->materialsFee).' materials' : '') : implode(' · ', array_map(static fn ($level): string => $level->name.': '.ProgramWords::levelPrices($level), $levels)) }}</dd>
            <dt>Seats</dt><dd data-testid="programFactSeats">{{ ProgramWords::seats($seats, $levels) }}</dd>
            <dt>Length</dt><dd data-testid="programFactLength">{{ ProgramWords::length($program->lengthSeconds) }}</dd>
            <dt>Agreements</dt><dd data-testid="programFactAgreements">{{ $agreementsAsked ? 'Asked' : 'Not asked' }}</dd>
            @php($toSign = $runs?->included?->agreements)
            @if ($toSign !== null)
                <dt>To sign</dt><dd data-testid="programFactToSign">{{ $toSign->items === [] ? 'Nothing' : implode(', ', array_map(static fn (object $sign): string => $sign->title, $toSign->items)).($toSign->nextCursor !== null ? ', and more' : '') }}</dd>
            @endif
            @if ($runs?->asks !== null)
                <dt>What it asks</dt>
                <dd data-testid="programFactAsks">
                    @if ($runs->asks === [])
                        Nothing
                    @else
                        <ul class="mb-0 ps-3">
                            @foreach ($runs->asks as $ask)
                                <li>{{ $ask->words }}</li>
                            @endforeach
                        </ul>
                    @endif
                </dd>
            @endif
            @foreach ($programTaxClasses['lines'] ?? [] as [$taxLine, $taxLabel, $taxName])
                <dt>{{ $taxLabel }}</dt><dd data-testid="classTaxClass-{{ $taxLine }}">{{ $taxName }}</dd>
            @endforeach
            @if ($itemIds !== [])
                <dt>Store items</dt><dd data-testid="programFactItems">{{ \App\Support\Admin\SystemWords::count(count($itemIds), 'item', 'items') }}</dd>
            @endif
            <dt>Documents and links</dt>
            <dd class="mb-0" data-testid="programFactDocuments">Documents: {{ $documentCount === 0 ? 'None' : $documentCount }} · Links: {{ $linkCount === 0 ? 'None' : $linkCount }}. They are set on the program.</dd>
        </dl>
        @if (($programTaxClasses['refusal'] ?? null) !== null)
            <x-refusal :refusal="$programTaxClasses['refusal']" />
        @endif
        @if ($soldOut !== [])
            <p class="mb-2" data-testid="pricingLevelsSoldOut">Sold out: {{ implode(', ', array_map(static fn (\App\ApiClient\PricingLevel $level): string => $level->name, $soldOut)) }}.</p>
        @endif
        <x-button :href="route('admin.programs.show', ['programId' => $program->id])" small testid="openProgram" operation="changeProgram">Open the program</x-button>
    @endif
</x-card>
