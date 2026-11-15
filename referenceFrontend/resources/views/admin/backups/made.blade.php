{{--
    One backup that was made, as the API gives it (App\ApiClient\LastGoodBackup): $made, and $when, the
    words for the moment it was made. The size is shown in units a person reads.
--}}
@php
    $bytes = $made->sizeBytes;
    $size = match (true) {
        $bytes >= 1_073_741_824 => number_format($bytes / 1_073_741_824, 1).' GB',
        $bytes >= 1_048_576 => number_format($bytes / 1_048_576, 1).' MB',
        $bytes >= 1024 => number_format($bytes / 1024, 1).' KB',
        default => number_format($bytes).' bytes',
    };
@endphp
<dl class="mb-0">
    <dt>{{ $when }}</dt>
    <dd><x-moment :at="$made->finishedAt" /></dd>
    <dt>Size</dt>
    <dd title="{{ number_format($bytes) }} bytes">{{ $size }}</dd>
    <dt>Sent to</dt>
    <dd>{{ $made->destination }}</dd>
    <dt>File</dt>
    <dd class="mb-0 text-break">{{ $made->location }}</dd>
</dl>
