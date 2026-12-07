@if ($paginator instanceof \Illuminate\Pagination\LengthAwarePaginator && $paginator->hasPages())
    @php
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        $start = max(1, $current - 2);
        $end = min($last, $current + 2);
    @endphp
    <nav class="pilem-pagination d-flex justify-content-between align-items-center flex-wrap gap-3 mt-4 pt-3"
         style="border-top: 1px solid var(--line);"
         aria-label="Pagination">
        <div class="small text-dim">
            {{ __('Menampilkan') }} <strong class="text-white">{{ $paginator->firstItem() }}–{{ $paginator->lastItem() }}</strong>
            {{ __('dari') }} <strong class="text-white">{{ $paginator->total() }}</strong> {{ __('film') }}
            <span class="ms-1">({{ __('Halaman') }} {{ $current }} / {{ $last }})</span>
        </div>

        <div class="d-flex align-items-center flex-wrap gap-1">
            {{-- Tombol Sebelumnya --}}
            @if ($paginator->onFirstPage())
                <span class="pilem-page-btn disabled" aria-disabled="true">&larr; {{ __('Sebelumnya') }}</span>
            @else
                <a href="{{ $paginator->previousPageUrl() }}" class="pilem-page-btn" rel="prev">&larr; {{ __('Sebelumnya') }}</a>
            @endif

            {{-- Halaman pertama + elipsis kiri --}}
            @if ($start > 1)
                <a href="{{ $paginator->url(1) }}" class="pilem-page-btn">1</a>
                @if ($start > 2)
                    <span class="pilem-page-ellipsis">&hellip;</span>
                @endif
            @endif

            {{-- Rentang halaman aktif --}}
            @for ($p = $start; $p <= $end; $p++)
                @if ($p === $current)
                    <span class="pilem-page-btn active" aria-current="page">{{ $p }}</span>
                @else
                    <a href="{{ $paginator->url($p) }}" class="pilem-page-btn">{{ $p }}</a>
                @endif
            @endfor

            {{-- Elipsis kanan + halaman terakhir --}}
            @if ($end < $last)
                @if ($end < $last - 1)
                    <span class="pilem-page-ellipsis">&hellip;</span>
                @endif
                <a href="{{ $paginator->url($last) }}" class="pilem-page-btn">{{ $last }}</a>
            @endif

            {{-- Tombol Berikutnya --}}
            @if ($paginator->hasMorePages())
                <a href="{{ $paginator->nextPageUrl() }}" class="pilem-page-btn" rel="next">{{ __('Berikutnya') }} &rarr;</a>
            @else
                <span class="pilem-page-btn disabled" aria-disabled="true">{{ __('Berikutnya') }} &rarr;</span>
            @endif
        </div>
    </nav>
@endif
