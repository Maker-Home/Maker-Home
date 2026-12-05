{{--
    The aside of a record's page (docs/codingStandards.md, A record's page that is its form is laid out one
    way, rule 6): a column of short cards of status, summaries and facts beside the sections
    (<x-record-section>), the same whatever tab of the head is open, and never a list. It is written inside
    `.mh-record`, after the sections. Its cards come in two groups: `lead`, the first cards, and the slot,
    the rest. From the kit's large breakpoint it stands at the right, a third of the width with a floor of
    the kit's narrowest card, the lead cards over the rest in one column. Below the breakpoint the lead
    cards stand before the sections and the rest after them (public/assets/app.css), so on a phone the
    order is the head with its tabs, the lead cards, the open section, then the rest of the aside. Its
    attributes go on the element; it is labelled "At a glance".
--}}
@props([])
<aside {{ $attributes->class(['mh-record-aside']) }} aria-label="At a glance" data-testid="recordAside">
    @if (isset($lead) && trim((string) $lead) !== '')
        <div class="mh-record-aside__lead" data-testid="recordAsideLead">{{ $lead }}</div>
    @endif
    @if (trim((string) $slot) !== '')
        <div class="mh-record-aside__rest" data-testid="recordAsideRest">{{ $slot }}</div>
    @endif
</aside>
