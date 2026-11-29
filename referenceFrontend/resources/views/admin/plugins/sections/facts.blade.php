{{--
    The facts section of a plugin's page after the form (App\Http\Controllers\Admin\Plugins\ShowPlugin): a short list of
    lines, each a label and a value in the API's words, the moment it is about after the value, and the
    value coloured where its tone says it is good, wants a look or is wrong.
--}}
@php
    use App\ApiClient\FactTone;
@endphp
<x-record-section id="pluginFacts" title="At a glance" card testid="sectionFacts">
    <dl class="mb-0" data-testid="pluginFacts">
        @foreach ($facts as $fact)
            <dt>{{ $fact->label }}</dt>
            <dd @class(['mb-0' => $loop->last, 'text-success' => $fact->tone === FactTone::Good, 'text-warning' => $fact->tone === FactTone::Warning, 'text-danger' => $fact->tone === FactTone::Fault]) data-testid="pluginFact">{{ $fact->value }}@if ($fact->at !== null), <x-moment :at="$fact->at" />@endif</dd>
        @endforeach
    </dl>
</x-record-section>
