{{--
    The admin's home in four bands (App\Http\Controllers\Admin\Home\ShowHome, QUE-1, D262): the head,
    with the day and how many things need attention; the shortcuts ($shortcuts), every one registered, a
    link each, drawn disabled where the person may not make the call its page reads by (`operation`), one to a form opening it
    in a modal (`modal`), as the form's own list does, the band not drawn where
    none is registered; under the heading Needs Attention a card for each thing that waits for a person
    ($cards, App\Support\Admin\Home\HomeCard), not drawn where nothing waits; and the numbers to watch
    ($tiles, App\Support\Admin\Home\HomeTile), a progress element under one that counts a part of a whole,
    not drawn where there is none; and What's new ($whatsNew), a card for each day, titled as the admin's pages
    write a day, holding each change as a line with its prefix as a badge, the cards in one box that scrolls inside itself (App\Support\Admin\Home\ChangelogEntry), not
    drawn where there is none. $taskListsRefusal and $numbersRefusal are the API's refusals, shown in their
    band; a refusal for want of a permission is none, and draws no band.
--}}
@php
    $need = count($cards);
    $needs = $taskListsRefusal !== null && $need === 0 ? '' : ($need === 0 ? 'Nothing needs attention.' : ($need === 1 ? '1 thing needs attention.' : $need.' things need attention.'));
@endphp
<x-layouts.admin title="Admin">
    <x-page-header title="Home"><span data-testid="homeLine">{{ trim($weekday.'. '.$needs) }}</span></x-page-header>

    @if ($shortcuts !== [])
        <section class="mb-4" aria-label="Shortcuts" data-testid="shortcuts">
            <div class="d-flex flex-wrap gap-2">
                @foreach ($shortcuts as $shortcut)
                    @if ($shortcut['modal'])
                        <x-button :href="$shortcut['href']" :icon="$shortcut['icon']" modal :testid="'shortcut-'.$shortcut['routeName']" :operation="$shortcut['operation']" data-mh-page>{{ $shortcut['label'] }}</x-button>
                    @else
                        <x-button :href="$shortcut['href']" :icon="$shortcut['icon']" :testid="'shortcut-'.$shortcut['routeName']" :operation="$shortcut['operation']">{{ $shortcut['label'] }}</x-button>
                    @endif
                @endforeach
            </div>
        </section>
    @endif

    @if ($cards !== [] || $taskListsRefusal !== null)
        <section class="mb-4" aria-labelledby="needsTitle" data-testid="needsAttention">
            <h2 class="h3 mb-3" id="needsTitle">Needs Attention @if ($need > 0)<span class="badge bg-warning-lt ms-1" data-testid="needCount">{{ $need }}</span>@endif</h2>
            @if ($taskListsRefusal !== null)
                <div class="mb-3"><x-refusal :refusal="$taskListsRefusal" /></div>
            @endif
            @if ($cards !== [])
                <x-tiles label="Needs Attention">
                    @foreach ($cards as $card)
                        <x-tile :href="$card->href" :label="$card->title" :figure="(string) $card->count" :note="$card->line" attention :testid="'need-'.$card->key" />
                    @endforeach
                </x-tiles>
            @endif
        </section>
    @endif

    @if ($tiles !== [] || $numbersRefusal !== null)
        <section class="mb-4" aria-labelledby="numbersTitle" data-testid="numbers">
            <h2 class="h3 mb-3" id="numbersTitle">Numbers to watch</h2>
            @if ($numbersRefusal !== null)
                <div class="mb-3"><x-refusal :refusal="$numbersRefusal" /></div>
            @endif
            @if ($tiles !== [])
                <x-tiles label="Numbers to watch">
                    @foreach ($tiles as $tile)
                        <x-tile :href="$tile->href" :label="$tile->label" :figure="$tile->figure" :note="$tile->note" :progress="$tile->progress" :testid="'number-'.$tile->key" />
                    @endforeach
                </x-tiles>
            @endif
        </section>
    @endif

    @if ($whatsNew !== [])
        <section class="mb-4" aria-labelledby="whatsNewTitle" data-testid="whatsNew">
            <h2 class="h3 mb-3" id="whatsNewTitle">What's new</h2>
            <div class="mh-whats-new" tabindex="0" data-testid="whatsNewScroll">
            @foreach ($whatsNew as $day)
                <x-card :title="$day['day']" :id="'whatsNewDay-'.$loop->iteration" :level="3" flush class="mb-3" testid="whatsNewDay">
                    <div class="list-group list-group-flush">
                        @foreach ($day['entries'] as $entry)
                            <div class="list-group-item d-flex align-items-start gap-2" data-testid="whatsNewEntry"><x-status :tone="$entry->tone()" class="flex-shrink-0 mt-1">{{ $entry->type }}</x-status><span>{{ $entry->text }}</span></div>
                        @endforeach
                    </div>
                </x-card>
            @endforeach
            </div>
        </section>
    @endif
</x-layouts.admin>
