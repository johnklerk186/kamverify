@props([
    'labels' => [],
    'values' => [],
    'orders' => [],
    'hints' => [],
    'unit' => 'XAF',
    'height' => 240,
    'ariaLabel' => 'Sales chart',
])

@php $chartId = 'lc-' . \Illuminate\Support\Str::random(8); @endphp

<div
    x-data="lineChart({
        labels: @js(array_values($labels)),
        values: @js(array_map('floatval', array_values($values))),
        orders: @js(array_map('intval', array_values($orders))),
        hints: @js(array_values($hints)),
        unit: @js($unit),
    })"
    class="relative w-full"
    role="img"
    aria-label="{{ $ariaLabel }}"
>
    <svg
        x-ref="svg"
        :viewBox="'0 0 ' + W + ' ' + H"
        class="w-full"
        :style="'height:' + {{ (int) $height }} + 'px'"
        preserveAspectRatio="none"
        @mousemove="onMove($event)"
        @mouseleave="hover = null"
    >
        <defs>
            <linearGradient id="{{ $chartId }}-fill" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0%" class="kv-chart-stop-a" stop-color="#4f46e5" stop-opacity="0.22"/>
                <stop offset="100%" class="kv-chart-stop-b" stop-color="#4f46e5" stop-opacity="0"/>
            </linearGradient>
        </defs>

        {{-- gridlines + y labels --}}
        <template x-for="g in gridValues()" :key="g.i">
            <g>
                <line :x1="padL" :x2="W - padR" :y1="g.y" :y2="g.y" class="stroke-ink-100" stroke-width="1" stroke-dasharray="3 4"/>
                <text :x="padL - 8" :y="g.y + 3" text-anchor="end" class="fill-ink-400" style="font-size:10px" x-text="compact(g.v)"></text>
            </g>
        </template>

        {{-- area + smooth line --}}
        <path :d="areaPath" :fill="'url(#{{ $chartId }}-fill)'" x-show="values.length > 1"></path>
        <path :d="linePath" class="kv-chart-line" fill="none" stroke="#4f46e5" stroke-width="2.5" stroke-linecap="round"
              x-show="values.length > 1" vector-effect="non-scaling-stroke"></path>

        {{-- single-point fallback dot --}}
        <template x-if="values.length === 1">
            <circle :cx="xAt(0)" :cy="yAt(values[0])" r="4" class="fill-brand-500"></circle>
        </template>

        {{-- hover guide + dot --}}
        <template x-if="hover !== null">
            <g>
                <line :x1="xAt(hover)" :x2="xAt(hover)" :y1="padT" :y2="H - padB" class="stroke-ink-300" stroke-width="1" stroke-dasharray="2 3"/>
                <circle :cx="xAt(hover)" :cy="yAt(values[hover])" r="4.5" class="fill-white stroke-brand-500" stroke-width="2.5"></circle>
            </g>
        </template>

        {{-- x labels --}}
        <template x-for="l in xLabels()" :key="l.i">
            <text :x="xAt(l.i)" :y="H - 8" text-anchor="middle" class="fill-ink-400" style="font-size:10px" x-text="l.text"></text>
        </template>
    </svg>

    {{-- tooltip --}}
    <div x-show="hover !== null" x-cloak
         class="pointer-events-none absolute z-10 -translate-x-1/2 -translate-y-full rounded-lg bg-ink-900 text-white px-3 py-2 text-xs shadow-xl whitespace-nowrap"
         :style="'left:' + tooltipX() + 'px; top:' + tooltipY() + 'px'">
        <template x-if="hover !== null">
            <div>
                <p class="font-semibold" x-text="hints[hover] || labels[hover]"></p>
                <p class="text-ink-300"><span x-text="fmt(values[hover]) + ' ' + unit"></span><template x-if="orders[hover] > 0"> · <span x-text="orders[hover] + ' order' + (orders[hover] === 1 ? '' : 's')"></span></template></p>
            </div>
        </template>
    </div>
</div>

<script>
    if (!window.lineChart) {
        window.lineChart = function (cfg) {
            return {
                labels: cfg.labels || [],
                values: cfg.values || [],
                orders: cfg.orders || [],
                hints: cfg.hints || [],
                unit: cfg.unit || 'XAF',
                hover: null,
                W: 720, H: 240,
                padL: 52, padR: 14, padT: 14, padB: 30,

                maxVal() { return Math.max(...this.values, 0.01); },
                xAt(i) {
                    const n = this.values.length;
                    if (n <= 1) return this.padL + (this.W - this.padL - this.padR) / 2;
                    return this.padL + (i / (n - 1)) * (this.W - this.padL - this.padR);
                },
                yAt(v) {
                    return this.padT + (1 - v / this.maxVal()) * (this.H - this.padT - this.padB);
                },
                // Catmull-Rom → cubic bezier smooth path through all points
                points() {
                    return this.values.map((v, i) => ({ x: this.xAt(i), y: this.yAt(v) }));
                },
                linePath() {
                    const p = this.points();
                    if (p.length < 2) return '';
                    let d = `M ${p[0].x} ${p[0].y}`;
                    for (let i = 0; i < p.length - 1; i++) {
                        const p0 = p[Math.max(0, i - 1)], p1 = p[i], p2 = p[i + 1], p3 = p[Math.min(p.length - 1, i + 2)];
                        const c1x = p1.x + (p2.x - p0.x) / 6, c1y = p1.y + (p2.y - p0.y) / 6;
                        const c2x = p2.x - (p3.x - p1.x) / 6, c2y = p2.y - (p3.y - p1.y) / 6;
                        d += ` C ${c1x} ${c1y}, ${c2x} ${c2y}, ${p2.x} ${p2.y}`;
                    }
                    return d;
                },
                areaPath() {
                    const line = this.linePath();
                    if (!line) return '';
                    const p = this.points();
                    const base = this.H - this.padB;
                    return `${line} L ${p[p.length - 1].x} ${base} L ${p[0].x} ${base} Z`;
                },
                gridValues() {
                    const out = [];
                    for (let i = 0; i <= 4; i++) {
                        const v = this.maxVal() * (4 - i) / 4;
                        out.push({ i, v, y: this.padT + (i / 4) * (this.H - this.padT - this.padB) });
                    }
                    return out;
                },
                xLabels() {
                    const n = this.labels.length;
                    if (!n) return [];
                    const step = Math.max(1, Math.ceil(n / 8));
                    const out = [];
                    for (let i = 0; i < n; i += step) out.push({ i, text: this.labels[i] });
                    if ((n - 1) % step !== 0) out.push({ i: n - 1, text: this.labels[n - 1] });
                    return out;
                },
                fmt(v) { return Math.round(v).toLocaleString('en-US'); },
                compact(v) {
                    return new Intl.NumberFormat('en', { notation: 'compact', maximumFractionDigits: 1 }).format(v);
                },
                onMove(e) {
                    const svg = this.$refs.svg;
                    if (!svg || this.values.length === 0) return;
                    const rect = svg.getBoundingClientRect();
                    const fx = (e.clientX - rect.left) / rect.width;
                    const n = this.values.length;
                    let i = n <= 1 ? 0 : Math.round(fx * (n - 1));
                    this.hover = Math.max(0, Math.min(n - 1, i));
                },
                tooltipX() {
                    if (this.hover === null) return 0;
                    const pct = (this.xAt(this.hover) / this.W) * 100;
                    return Math.max(9, Math.min(91, pct));
                },
                tooltipY() {
                    if (this.hover === null) return 0;
                    const pct = this.yAt(this.values[this.hover]) / this.H;
                    return Math.max(30, Math.min(80, pct * 100));
                },
                setData(labels, values, orders, hints) {
                    this.labels = labels || [];
                    this.values = (values || []).map(Number);
                    this.orders = (orders || []).map(Number);
                    this.hints = hints || [];
                    this.hover = null;
                },
            };
        };
    }
</script>
