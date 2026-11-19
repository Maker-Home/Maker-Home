{{--
    One version of an agreement shown whole (App\Http\Controllers\Admin\Agreements\ShowAgreementVersion,
    AGR-1), at the reading width: $agreement's name and $version's number, when it took effect, whether it
    is the one people sign now, where it asks everyone to sign again the day by which they must (AGR-3),
    its exact text as plain text, one paragraph a line ($paragraphs), and the links to the version before
    it and after it.
--}}
@use('App\Support\Admin\MembershipWords')
@php
    $title = $agreement->name.', version '.$version->number;
    $latest = $agreement->currentVersion->number;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-page-header :title="$title" :back="route('admin.agreements.index')" back-label="Agreements">
        Took effect <x-moment :at="$version->takesEffectAt" />.
        {{ $version->current ? 'This is the version people sign now.' : 'An earlier version: people sign version '.$latest.' now.' }}
    </x-page-header>
    @if ($version->signAgainBy !== null)
        <p data-testid="agreementSignAgainBy">Everyone who signed an earlier version must sign this one by {{ MembershipWords::day($version->signAgainBy) }}.</p>
    @endif
    <section class="card mb-3" aria-label="{{ $title }}" data-testid="agreementVersionText">
        <div class="card-body">
            @foreach ($paragraphs as $paragraph)
                <p @class(['mb-0' => $loop->last])>{{ $paragraph }}</p>
            @endforeach
        </div>
    </section>
    <nav class="btn-list" aria-label="Other versions">
        @if ($version->number > 1)
            <a class="btn btn-outline-primary" href="{{ route('admin.agreements.version', ['agreementKey' => $agreement->key, 'versionNumber' => $version->number - 1]) }}" data-testid="earlierVersion">Version {{ $version->number - 1 }}</a>
        @endif
        @if ($version->number < $latest)
            <a class="btn btn-outline-primary" href="{{ route('admin.agreements.version', ['agreementKey' => $agreement->key, 'versionNumber' => $version->number + 1]) }}" data-testid="laterVersion">Version {{ $version->number + 1 }}</a>
        @endif
    </nav>
</x-layouts.admin>
