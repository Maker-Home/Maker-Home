{{--
    The facts section of a plugin's page after the form (App\Http\Controllers\Admin\Plugins\ShowPlugin): a short list of
    lines, each a label and a value in the API's words, the moment it is about after the value, and the
    value coloured where its tone says it is good, wants a look or is wrong.
--}}
@php
    use App\ApiClient\DetailTone;
@endphp
<x-record-section id="pluginDetails" title="At a glance" card testid="sectionFacts">
    <dl class="mb-0" data-testid="pluginDetails">
        @foreach ($facts as $fact)
            <dt>{{ $fact->label }}</dt>
            <dd @class(['mb-0' => $loop->last, 'text-success' => $fact->tone === DetailTone::Good, 'text-warning' => $fact->tone === DetailTone::Warning, 'text-danger' => $fact->tone === DetailTone::Fault]) data-testid="pluginDetail">{{ $fact->value }}@if ($fact->at !== null), <x-moment :at="$fact->at" />@endif</dd>
        @endforeach
    </dl>
</x-record-section>
