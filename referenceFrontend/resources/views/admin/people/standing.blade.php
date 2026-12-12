{{--
    A standing as a status, its words and its tone those of App\Support\Admin\MembershipWords, the tone
    saying whether it needs attention: $standing is the client's MembershipStatus, or the text of one a newer server
    sends that this frontend does not know, which reads as its words in grey.
--}}
@php
    $value = $standing instanceof \BackedEnum ? (string) $standing->value : $standing;
    $known = \App\ApiClient\MembershipStatus::tryFrom($value) ?? $value;
@endphp
<x-status :tone="\App\Support\Admin\MembershipWords::standingTone($known)" data-testid="standingBadge">{{ \App\Support\Admin\MembershipWords::standing($known) }}</x-status>
