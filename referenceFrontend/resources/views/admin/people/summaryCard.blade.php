{{--
    The Summary card of the At a glance column of a person's page (ADM-2, PAY-32, <x-record-aside> `lead`),
    read from what the page reads anyway, with no read of its own. A description list: Standing; Plan and
    Paid through, "None" where there is none, each where the read gave the standing; then, where the caller
    may open Billing, Owed now, Overdue, Credit and Next charge, each a link to the Billing tab, from the
    account the Billing tab reads ($account), the credit kept as PAY-32 asks, the next charge with each of its lines, the changes that made its price
    and the taxes it includes under it, or "Not shown" where the account was refused; then Agreements, how
    many asked of the person are not signed or "All signed", a link to the Overview tab, where the read gave
    them; Access cards, how many are current, Certifications, how many are current or due for renewal, and
    Badge, how many phones it works on, each a link to the Access tab, where the read gave each; and Violations,
    the points of those that count and the threshold they reach, or None counting, a link to the Violations tab,
    where the read gave the tally to a caller who reads violations; ID check, "Not checked" or the day of the
    newest check, and Affiliations, how many hold now, each a link to the Overview tab, where the read gave
    them; Roles, how many the person holds now, a link to the Account tab, where the read gave them; and Guardians,
    how many, a link to the Overview tab, where the Guardians card is drawn. A line
    whose read the caller may not make is left out. At its foot, where the caller may open Billing, the
    button to their account. It is the part personSummary, which the presses that change what it sums up
    redraw: Suspend and Reinstate (ShowPerson::STANDING), a billing press (PayerBillingReader::BILLED), a
    paper signature's scan (ShowPerson::AGREEMENTS), an access card (PersonAccessReader::CARDS), a badge
    (PersonAccessReader::BADGE), a certification granted or revoked, and a violation withdrawn or reviewed
    (PersonViolationsReader::PARTS), a save of Check ID (ShowPerson::IDENTITY) and an affiliation recorded or
    ended (ShowPerson::AFFILIATIONS) and a guardian added or removed (ShowPerson::GUARDIANS).
--}}
@use('App\ApiClient\CertificationState')
@use('App\Support\Admin\IncludeStatus')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Admin\PersonSections')
@use('App\Support\Api\ShownRefusal')
@php
    $listed = static fn (mixed $list): ?array => is_object($list) && ! $list instanceof ShownRefusal && ! $list instanceof IncludeStatus && property_exists($list, 'items') ? $list->items : null;
    $count = static fn (int $many, string $one, string $more, string $none = 'None'): string => $many === 0 ? $none : $many.' '.($many === 1 ? $one : $more);
    $agreementItems = $listed($agreements ?? null);
    $notSigned = $agreementItems === null ? null : count(array_filter($agreementItems, static fn (object $agreement): bool => $agreement->asked && ! $agreement->current));
    $cardItems = $listed($accessCards ?? null);
    $certificationItems = $listed($certifications ?? null);
    $phoneItems = $listed($phones ?? null);
    $checkItems = $listed($identityChecks ?? null);
    $affiliationItems = $listed($affiliations ?? null);
    $money = $sections->opens(PersonSections::BILLING);
    $billing = '#'.PersonSections::BILLING;
    $access = '#'.PersonSections::ACCESS;
@endphp
<x-card title="Summary" id="summaryTitle" part="personSummary" testid="summary" :level="2">
    <dl class="mb-0">
        @if ($person->standing !== null)
            <dt>Standing</dt>
            <dd data-testid="summaryStanding">@include('admin.people.standing', ['standing' => $person->standing])@if ($person->suspended === true) <x-status tone="danger">Suspended</x-status>@endif</dd>
            <dt>Plan</dt><dd data-testid="summaryPlan">{{ $person->plan?->name ?? 'None' }}</dd>
            @php($waitingFirstTerm = $person->paidThrough === null ? array_find($person->memberships ?? [], static fn (\App\ApiClient\Membership $membership): bool => \App\Support\Portal\MembershipChoices::firstTermWaits($membership)) : null)
            <dt>Paid through</dt><dd data-testid="summaryPaidThrough" @if ($waitingFirstTerm !== null && MembershipWords::firstTermLatest($waitingFirstTerm) !== null) title="{{ MembershipWords::firstTermLatest($waitingFirstTerm) }}" @endif>{{ $waitingFirstTerm !== null ? MembershipWords::paidThrough($waitingFirstTerm) : MembershipWords::day($person->paidThrough, 'None') }}</dd>
        @endif
        @if ($money && ($account ?? null) !== null)
            <dt>Owed now</dt><dd data-testid="owed"><a href="{{ $billing }}">{{ MoneyWords::money($account->owed) }}</a></dd>
            <dt>Overdue</dt><dd data-testid="overdue"><a href="{{ $billing }}">{{ MoneyWords::isNothing($account->overdue) ? 'None' : MoneyWords::money($account->overdue) }}</a></dd>
            <dt>Credit</dt><dd data-testid="inCredit"><a href="{{ $billing }}">{{ MoneyWords::isNothing($account->inCredit) ? 'None' : MoneyWords::money($account->inCredit) }}</a></dd>
            <dt>Next charge</dt>
            <dd data-testid="nextCharge">
                <a href="{{ $billing }}">@if ($account->nextCharge !== null){{ MoneyWords::money($account->nextCharge->total) }} on {{ MembershipWords::day($account->nextCharge->dueOn) }}@else Nothing falls due @endif</a>
                @if ($account->nextCharge !== null)
                    <ul class="list-unstyled mb-0 small" data-testid="nextChargeLines">
                        @foreach ($account->nextCharge->lines as $line)
                            <li class="d-flex justify-content-between gap-2" data-testid="nextChargeLine"><span>{{ $line->words }}</span><span>{{ MoneyWords::money($line->total) }}</span></li>
                            @foreach ($line->priceChanges as $change)
                                <li class="d-flex justify-content-between gap-2 ps-3 text-secondary" data-testid="nextChargePriceChange"><span>{{ $change->reason }}</span><span>{{ MoneyWords::money($change->amount) }}</span></li>
                            @endforeach
                        @endforeach
                    </ul>
                    @if ($account->nextCharge->taxes !== [])
                        <div class="text-secondary small" data-testid="nextChargeTaxes">Includes
                            @foreach ($account->nextCharge->taxes as $tax)
                                <span data-testid="nextChargeTax">{{ $tax->name }} {{ MoneyWords::money($tax->amount) }}</span>{{ $loop->last ? '' : ',' }}
                            @endforeach
                        </div>
                    @endif
                @endif
            </dd>
        @elseif ($money)
            <dt>Owed now</dt><dd data-testid="owed">Not shown</dd>
            <dt>Overdue</dt><dd data-testid="overdue">Not shown</dd>
            <dt>Credit</dt><dd data-testid="inCredit">Not shown</dd>
            <dt>Next charge</dt><dd data-testid="nextCharge">Not shown</dd>
        @endif
        @if ($notSigned !== null)
            <dt>Agreements</dt><dd data-testid="summaryAgreements"><a href="#{{ PersonSections::OVERVIEW }}">{{ $agreementItems === [] ? 'None' : ($notSigned === 0 ? 'All signed' : $notSigned.' not signed') }}</a></dd>
        @endif
        @if ($cardItems !== null)
            <dt>Access cards</dt><dd data-testid="summaryAccessCards"><a href="{{ $access }}">{{ $count(count(array_filter($cardItems, static fn (object $card): bool => $card->unassignedAt === null)), 'current', 'current') }}</a></dd>
        @endif
        @if ($certificationItems !== null)
            <dt>Certifications</dt><dd data-testid="summaryCertifications"><a href="{{ $access }}">{{ $count(count(array_filter($certificationItems, static fn (object $holding): bool => in_array($holding->state, [CertificationState::Current, CertificationState::DueForRenewal], true))), 'current', 'current') }}</a></dd>
        @endif
        @if ($person->violations !== null)
            @php($violationThreshold = \App\Support\Admin\ViolationWords::threshold($person->violations->thresholdReached))
            <dt>Violations</dt><dd data-testid="summaryViolations"><a href="#{{ PersonSections::VIOLATIONS }}" @class(['text-danger' => $violationThreshold !== null])>{{ $person->violations->counting === 0 ? 'None counting' : \App\Support\Admin\ViolationWords::points($person->violations->points).($violationThreshold !== null ? ', '.lcfirst($violationThreshold) : '') }}</a></dd>
        @endif
        @if ($phoneItems !== null)
            <dt>Badge</dt><dd data-testid="summaryBadge"><a href="{{ $access }}">{{ $count(count(array_filter($phoneItems, static fn (object $phone): bool => $phone->revokedAt === null)), 'phone', 'phones') }}</a></dd>
        @endif
        @if ($checkItems !== null)
            <dt>ID check</dt>
            <dd data-testid="summaryIdentityCheck">
                @if ($checkItems === [])
                    <a href="#{{ PersonSections::OVERVIEW }}">Not checked</a>
                @else
                    <a href="#{{ PersonSections::OVERVIEW }}"><x-moment :at="$checkItems[0]->checkedAt" day /></a>
                @endif
            </dd>
        @endif
        @if ($affiliationItems !== null)
            <dt>Affiliations</dt><dd data-testid="summaryAffiliations"><a href="#{{ PersonSections::OVERVIEW }}">{{ $count(count(array_filter($affiliationItems, static fn (object $affiliation): bool => $affiliation->holds)), 'current', 'current') }}</a></dd>
        @endif
        @if ($person->roles !== null)
            <dt>Roles</dt><dd data-testid="summaryRoles"><a href="#{{ PersonSections::ACCOUNT }}">{{ $count(count($person->roles), 'role', 'roles') }}</a></dd>
        @endif
        @if ($person->guardians !== null && $person->guardianOf !== null)
            <dt>Guardians</dt><dd data-testid="summaryGuardians"><a href="#{{ PersonSections::OVERVIEW }}">{{ $count(count($person->guardians), 'guardian', 'guardians') }}</a></dd>
        @endif
    </dl>
    @if ($money)
        <x-button :href="route('admin.accounts.show', ['personId' => $person->id])" testid="toAccount" class="mt-3">Account</x-button>
    @endif
</x-card>
