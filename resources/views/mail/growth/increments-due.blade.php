{{-- Values are escaped in IncrementsDue::content(). --}}
<x-mail::message>
Hello {{ $greetName }},

These increments are due soon. Propose each one (or skip the cycle) on the Increments page.

<x-mail::panel>
@foreach ($lines as $line)
{{ $line }}<br>
@endforeach
</x-mail::panel>

<x-mail::button :url="$url">
Open Increments
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
