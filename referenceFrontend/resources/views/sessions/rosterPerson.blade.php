{{--
    One person's sheet of a roster (App\Services\Sessions\RosterSheet, POR-12, EVT-9), in the layout of the
    roster it was opened from ($layout): <x-feature::sessions.roster.sheet> with what $sheet holds. More on the person's row
    opens it in the modal; with script off it is a page of its own. Where the roster could not be read
    ($readRefused) the server's words stand in the sheet's place, with the way back to the roster ($back).
--}}
<x-dynamic-component :component="$layout" :title="$title" width="reading">
    @if ($sheet === null)
        <x-page-header :title="$title" :back="$back" back-label="Roster" />
        <div data-testid="rosterSheetRefused"><x-refusal :refusal="$readRefused" /></div>
    @else
        <x-feature::sessions.roster.sheet :name="$sheet['name']" :line="$sheet['line']" :back="$sheet['back']" :acts="$sheet['acts']" :email="$sheet['email'] ?? null"
                        :guests="$sheet['guests']" :refusal="$sheet['refusal']" :option="$sheet['option'] ?? null"
                        :notes="$sheet['notes'] ?? []" :not-completed="$sheet['notCompleted'] ?? null" :messages="$sheet['messages'] ?? null"
                        :message-count="$sheet['messageCount'] ?? 0" :codes="$sheet['codes'] ?? null" :arrive="$sheet['arrive'] ?? null" :complete="$sheet['complete'] ?? null" />
    @endif
</x-dynamic-component>
