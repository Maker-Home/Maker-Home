{{--
    The badge page as the approved sketch shows it (kit/sketch.blade.php), drawn by its layout,
    <x-layouts.badge>: no menu, the organization's name and Close, which leads back to the member's home
    of the kit; the white panel, holding the QR icon as a placeholder, since the code is drawn by the
    badge page itself; the line for the next code; a sample name; and the line under them.
--}}
<x-layouts.badge :title="$sketch->title()" :close="$memberHome" :home="$memberHome" site-name="Sample organization" name="Sample Person" turn="New code in 5 seconds">
    <x-icon name="qrcode" />
</x-layouts.badge>
