{{-- EA-6/7: pagination in The Register (Laravel's stock view failed contrast in dark mode and put ARIA on a span). --}}
@if ($paginator->hasPages())
    <nav class="rg-pager" aria-label="Pages">
        @unless ($paginator->onFirstPage())
            <a class="dot-btn" href="{{ $paginator->previousPageUrl() }}" rel="prev">Previous</a>
        @endunless

        <span class="dot-note" aria-current="page">
            Page {{ $paginator->currentPage() }}@if (method_exists($paginator, 'lastPage')) of {{ $paginator->lastPage() }}@endif
        </span>

        @if ($paginator->hasMorePages())
            <a class="dot-btn" href="{{ $paginator->nextPageUrl() }}" rel="next">Next</a>
        @endif
    </nav>
@endif
