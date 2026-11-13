{{-- A job's parameters, by name, each value as its JSON; a dash when it has none. --}}
@if ($parameters === [])
    <span class="text-secondary">—</span>
@else
    <ul class="list-unstyled mb-0">
        @foreach ($parameters as $parameterName => $parameterValue)
            <li><code>{{ $parameterName }}</code>: {{ is_string($parameterValue) ? $parameterValue : json_encode($parameterValue) }}</li>
        @endforeach
    </ul>
@endif
