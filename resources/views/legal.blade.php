{{-- EA-6: the privacy, terms and cookie pages in The Register (they used a guest layout that never loaded its stylesheet). --}}
<x-app-layout>
    <x-slot name="title">{{ $heading }}</x-slot>
    <div class="page-pad" style="max-width:780px;">
        <h1>{{ $heading }}</h1>
        <article class="rg-prose">
            {!! $body !!}
        </article>
    </div>
</x-app-layout>
