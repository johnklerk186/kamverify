{{-- Christmas snowfall overlay — rendered by every layout when the
     seasonal theme is active. Deterministic pseudo-random layout so
     flakes don't jump between page loads; pure CSS animation. --}}
@if($christmas ?? false)
<div class="kv-christmas-snow" aria-hidden="true">
    @for($i = 0; $i < 26; $i++)
        @php
            $size   = 2 + ($i % 4);                    // 2–5px
            $left   = ($i * 37 + 11) % 100;            // spread across width
            $delay  = ($i * 0.9) % 9;                  // staggered start
            $dur    = 9 + ($i % 5) * 2;                // 9–17s fall time
            $sway   = (($i % 2) * 2 - 1) * (20 + ($i % 3) * 15); // ±20–50px drift
            $op     = 0.55 + (($i * 7) % 4) * 0.1;     // 0.55–0.85
        @endphp
        <span class="kv-flake" style="
            left: {{ $left }}%;
            width: {{ $size }}px; height: {{ $size }}px;
            opacity: {{ $op }};
            animation-delay: -{{ $delay }}s;
            animation-duration: {{ $dur }}s;
            --kv-sway: {{ $sway }}px;
        "></span>
    @endfor
</div>
@endif
