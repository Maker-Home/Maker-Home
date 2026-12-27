{{--
    A facts section of a plugin's page: a short list of lines, each a label and a value in the API's words, the
    moment it is about after the value, and the value coloured where its tone says it is good, wants a look or
    is wrong. The core's own stands after the form, as At a glance (#pluginFacts); one the plugin describes
    is drawn with its own heading and id ($factsId, $factsTitle).
--}}
@php
    use App\ApiClient\PluginTone;
    $factsId ??= 'pluginFacts';
    $factsTitle ??= 'At a glance';
@endphp
<x-record-section :id="$factsId" :title="$factsTitle" card testid="sectionFacts">
    <dl class="mb-0" data-testid="pluginFacts">
        @foreach ($facts as $fact)
            <dt>{{ $fact->label }}</dt>
            <dd @class(['mb-0' => $loop->last, 'text-success' => $fact->tone === PluginTone::Good, 'text-warning' => $fact->tone === PluginTone::Warning, 'text-danger' => $fact->tone === PluginTone::Fault]) data-testid="pluginFact">{{ $fact->value }}@if ($fact->at !== null), <x-moment :at="$fact->at" />@endif</dd>
        @endforeach
    </dl>
</x-record-section>
