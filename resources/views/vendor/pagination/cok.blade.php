{{--
  The City of Kigali pager.

  Laravel's bundled pagination views are written for Tailwind or
  Bootstrap, neither of which this platform loads, so ->links() rendered
  a column of unstyled markup in the middle of a page that is otherwise
  held to one design system. This is the same markup the registry's own
  tables are, square and in the brand palette.

  It names the range as well as the pages - "26-50 of 318" - because a
  Secretary working a queue down needs to know how much of it is left,
  not only which page they are on.
--}}
@if ($paginator->hasPages())
  <nav class="pager" role="navigation" aria-label="Pagination">

    <div class="pg-count">
      Showing <strong>{{ $paginator->firstItem() }}&ndash;{{ $paginator->lastItem() }}</strong>
      of <strong>{{ $paginator->total() }}</strong>
    </div>

    <div class="pg-steps">
      @if ($paginator->onFirstPage())
        <span class="pg-btn off" aria-disabled="true">&lsaquo; Previous</span>
      @else
        <a class="pg-btn" href="{{ $paginator->previousPageUrl() }}" rel="prev">&lsaquo; Previous</a>
      @endif

      @foreach ($elements as $element)
        @if (is_string($element))
          <span class="pg-gap">{{ $element }}</span>
        @endif

        @if (is_array($element))
          @foreach ($element as $page => $url)
            @if ($page == $paginator->currentPage())
              <span class="pg-btn on" aria-current="page">{{ $page }}</span>
            @else
              <a class="pg-btn" href="{{ $url }}">{{ $page }}</a>
            @endif
          @endforeach
        @endif
      @endforeach

      @if ($paginator->hasMorePages())
        <a class="pg-btn" href="{{ $paginator->nextPageUrl() }}" rel="next">Next &rsaquo;</a>
      @else
        <span class="pg-btn off" aria-disabled="true">Next &rsaquo;</span>
      @endif
    </div>
  </nav>
@endif

@once
@push('styles')
<style>
  .pager{display:flex;align-items:center;justify-content:space-between;gap:16px;
         flex-wrap:wrap;margin-top:20px;padding-top:16px;border-top:1px solid var(--border)}
  .pg-count{font-family:var(--f-head);font-size:var(--fs-sm);color:var(--tertiary);
            letter-spacing:.3px}
  .pg-count strong{color:var(--ink)}
  .pg-steps{display:flex;align-items:center;gap:4px;flex-wrap:wrap}
  .pg-btn{display:inline-block;min-width:34px;padding:7px 11px;text-align:center;
          font-family:var(--f-head);font-size:var(--fs-sm);font-weight:600;text-decoration:none;
          border:1px solid var(--border);color:var(--blue);background:var(--white)}
  a.pg-btn:hover{border-color:var(--primary);background:var(--canvas)}
  a.pg-btn:focus-visible{outline:2px solid var(--primary);outline-offset:1px}
  .pg-btn.on{background:var(--blue);border-color:var(--blue);color:#fff}
  .pg-btn.off{color:var(--disabled);background:var(--canvas)}
  .pg-gap{padding:0 4px;color:var(--tertiary);font-family:var(--f-head);font-size:var(--fs-sm)}
</style>
@endpush
@endonce
