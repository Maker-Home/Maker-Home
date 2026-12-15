{{--
    The card Set on the program, beside a session's Details on its page and on New session where the program
    is known as the page is drawn (docs/design.md EVT-1): the program's facts, which every session of it reads,
    read only, under the line that they are the program's: its type, description, picture (drawn small where it
    has one), categories, who can come with each age band that does not come on its own,
    price, seats, length, whether it asks agreements, its lines' tax classes where they are set apart
    ($programTaxClasses, ProgramTaxClasses::forClass()) and its Store items, with Open the program, its form,
    drawn disabled with the kit's sentence for a person who may not change the program. $program is
    the program as readProgram answered it, or a ShownRefusal, drawn in its words. On a session's page
    ($session) each fact but the length is the session's own read, which answers what it runs at: its
    program's while it stands, and the copies it keeps once over or canceled (EVT-1), with the levels sold out
    named under them. The price of one level is its member's, its nonmember's and its materials fee where
    there is one.
--}}
@use('App\ApiClient\Program')
@use('App\Http\Controllers\Admin\Programs\ProgramWords')
@use('App\Support\Admin\Sessions\SessionWords')
@use('App\Support\Api\ShownRefusal')
<x-card title="Set on the program" id="sessionProgramFactsTitle" testid="programFacts" :level="3">
    @if ($program instanceof ShownRefusal)
        <x-refusal :refusal="$program" />
    @else
        @php
            // A session's own read answers what it runs at; New session has only its program's.
            $runs = $session ?? null;
            $levels = ProgramWords::offered($runs?->pricingLevels ?? $program->pricingLevels);
            $oneLevel = count($levels) <= 1 ? ($levels[0] ?? null) : null;
            $soldOut = array_values(array_filter($levels, static fn (\App\ApiClient\PricingLevel $level): bool => $level->soldOut === true));
            $description = \App\Support\Portal\VersionBody::description($runs !== null ? $runs->description : $program->description);
            $categories = $runs?->categories ?? $program->categories;
            $whoCanCome = $runs?->whoCanCome ?? $program->whoCanCome;
            $seats = $runs !== null ? $runs->seats?->limit : $program->seats;
            $agreementsAsked = $runs?->agreementsAsked ?? $program->agreementsAsked;
            $itemIds = $runs?->itemIds ?? $program->itemIds;
        @endphp
        <p class="form-hint mt-0">Its name, description, picture, categories, who can come, prices, seats and store items are the program's, for every session of it.</p>
        <dl class="mb-3">
            <dt>Type</dt><dd data-testid="programFactType">{{ SessionWords::programType($runs?->type ?? $program->type) }}</dd>
            <dt>Description</dt>
            <dd data-testid="programFactDescription">
                @if ($description->isEmpty())
                    None
                @else
                    <x-feature::documents.version-body :body="$description" :level="4" />
                @endif
            </dd>
            <dt>Picture</dt>
            <dd data-testid="programFactPicture">
                @if ($program->picture === null)
                    None
                @else
                    <x-picture size="thumb" :picture="$program->picture" :alt="$program->name" lazy testid="programPicture" />
                @endif
            </dd>
            <dt>Categories</dt><dd data-testid="programFactCategories">{{ $categories === [] ? 'None' : implode(', ', array_map(static fn ($category): string => $category->name, $categories)) }}</dd>
            <dt>Who can come</dt><dd data-testid="programFactWho">{{ SessionWords::whoCanCome($whoCanCome) }}</dd>
            <dt>Price</dt><dd data-testid="programFactPrice">{{ count($levels) <= 1 ? ProgramWords::price($oneLevel?->memberPrice).' member · '.ProgramWords::price($oneLevel?->nonmemberPrice).' nonmember'.($oneLevel?->materialsFee !== null && $oneLevel->materialsFee->amount > 0 ? ' · '.ProgramWords::fee($oneLevel->materialsFee).' materials' : '') : implode(' · ', array_map(static fn ($level): string => $level->name.': '.ProgramWords::levelPrices($level), $levels)) }}</dd>
            <dt>Seats</dt><dd data-testid="programFactSeats">{{ ProgramWords::seats($seats, $levels) }}</dd>
            <dt>Length</dt><dd data-testid="programFactLength">{{ ProgramWords::length($program->lengthSeconds) }}</dd>
            <dt>Agreements</dt><dd data-testid="programFactAgreements">{{ $agreementsAsked ? 'Asked' : 'Not asked' }}</dd>
            @foreach ($programTaxClasses['lines'] ?? [] as [$taxLine, $taxLabel, $taxName])
                <dt>{{ $taxLabel }}</dt><dd data-testid="classTaxClass-{{ $taxLine }}">{{ $taxName }}</dd>
            @endforeach
            <dt>Store items</dt><dd class="mb-0" data-testid="programFactItems">{{ $itemIds === [] ? 'None' : \App\Support\Admin\SystemWords::count(count($itemIds), 'item', 'items') }}</dd>
        </dl>
        @if ($soldOut !== [])
            <p class="mb-2" data-testid="pricingLevelsSoldOut">Sold out: {{ implode(', ', array_map(static fn (\App\ApiClient\PricingLevel $level): string => $level->name, $soldOut)) }}.</p>
        @endif
        @if (($programTaxClasses['refusal'] ?? null) !== null)
            <x-refusal :refusal="$programTaxClasses['refusal']" />
        @endif
        <x-button :href="route('admin.programs.show', ['programId' => $program->id])" small testid="openProgram" operation="changeProgram">Open the program</x-button>
    @endif
</x-card>
