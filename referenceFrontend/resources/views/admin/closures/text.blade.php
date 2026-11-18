{{-- A text a person wrote, such as an announcement, a paragraph for each line; $testid marks it. --}}
<div data-testid="{{ $testid }}">
    @foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line)
        @if (trim($line) !== '')
            <p @class(['mb-0' => $loop->last])>{{ $line }}</p>
        @endif
    @endforeach
</div>
