{{-- A task's options, each by its name in words with its value, Yes or No for a yes or no; None when it has none. --}}
@if ($parameters === [])
    <span class="text-secondary">None</span>
@else
    <ul class="list-unstyled mb-0">
        @foreach ($parameters as $parameterName => $parameterValue)
            <li>{{ \App\Support\Admin\Words::of((string) $parameterName) }}: {{ match (true) { $parameterValue === true => 'Yes', $parameterValue === false => 'No', is_string($parameterValue) => $parameterValue, default => json_encode($parameterValue) } }}</li>
        @endforeach
    </ul>
@endif
