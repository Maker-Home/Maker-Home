{{--
    About this plugin, the first section of its page, before the form (App\Http\Controllers\Admin\Plugins\ShowPlugin),
    drawn where the API answers its settings, as text, a part of the page (#pluginManifest) that a change of
    its state redraws: its status, what it is used for, what it can do in words, the access to give its key,
    the address to give the outside system, and its id at the foot.
--}}
@php
    use App\Support\Admin\IntegrationWords;
    $abilities = array_values(array_filter(array_map(static fn (string $ability): ?string => IntegrationWords::ability($plugin->capability, $ability), $settings->abilities)));
@endphp
<x-record-section id="pluginManifest" title="About this plugin" card testid="sectionManifest" data-mh-part>
    <dl class="mb-0" data-testid="manifest">
        <dt>Status</dt>
        <dd>{{ IntegrationWords::pluginState($settings->state) }}@if (! $settings->fits), but not used here @endif</dd>
        <dt>Type</dt>
        <dd>{{ IntegrationWords::capability($plugin->capability) }}</dd>
        <dt>What it can do</dt>
        <dd data-testid="abilities">
            @if ($abilities === [])
                Nothing extra
            @else
                <ul class="mb-0 ps-3">
                    @foreach ($abilities as $ability)
                        <li>{{ $ability }}</li>
                    @endforeach
                </ul>
            @endif
        </dd>
        <dt>Required permissions</dt>
        <dd data-testid="leastAuthority">{{ $settings->leastAuthority ?? 'None stated' }}</dd>
        <dt>Webhook URL</dt>
        <dd class="text-break">{{ $settings->incomingWebhookAddress ?? 'None. A plugin has one only if it takes incoming webhooks, and only while it is not off and can run.' }}</dd>
        <dt>Plugin id</dt>
        <dd class="mb-0"><code data-testid="pluginId">{{ $plugin->id }}</code></dd>
    </dl>
</x-record-section>
