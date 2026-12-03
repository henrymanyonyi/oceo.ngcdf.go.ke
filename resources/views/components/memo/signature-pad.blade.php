@use('App\Support\Ui')
{{--
    The signature pad (App\Services\SignatureRegistry): the officer draws their signature with a mouse,
    a finger or a pen, in black or blue ink (3 December 2026). The drawing is put in the Livewire property named by `model` as a PNG data URI
    (deferred, sent with the next action); the server checks the pixels and keeps a clean copy. Nothing
    is uploaded. The canvas is SignatureRegistry::WIDTH × HEIGHT pixels, shown at the width available.

    Every stroke is kept as points, so choosing the other ink recolours the whole signature, and the pen's width
    follows the speed of the hand (a pen's pressure where the device gives it): about 6 to 10 pixels on the
    1200-pixel canvas, like a standard ballpoint, smoothed so the line stays natural. The chosen ink is remembered
    for the browser session, so it is the same on the next pad.
--}}
@props(['model', 'id' => 'sig-pad'])
<div wire:ignore
    x-data="{
        inks: { black: '#111111', blue: '#1d3a9e' },
        ink: 'black',
        drawing: false,
        strokes: [],
        stroke: null,
        ctx: null,
        narrow: false,
        scale: 1,
        locked: [],
        init() {
            // A phone gets a taller pad (900 × 540, shown about 5:3) so there is room to sign; it is fitted into the
            // standard 1200 × 400 picture when it is sent, never stretched. Elsewhere the pad is the standard size.
            this.narrow = window.matchMedia('(max-width: 639px)').matches;
            if (this.narrow) {
                this.$refs.canvas.width = 900;
                this.$refs.canvas.height = 540;
                this.$refs.canvas.style.aspectRatio = '5 / 3';
                this.scale = 1.25;
            }
            this.ctx = this.$refs.canvas.getContext('2d');
            this.ctx.lineCap = 'round';
            this.ctx.lineJoin = 'round';
            try { this.ink = sessionStorage.getItem('oceo.signature.ink') === 'blue' ? 'blue' : 'black'; } catch (e) { /* storage blocked */ }
        },
        point(e) {
            const r = this.$refs.canvas.getBoundingClientRect();
            return { x: (e.clientX - r.left) * (this.$refs.canvas.width / r.width), y: (e.clientY - r.top) * (this.$refs.canvas.height / r.height), t: e.timeStamp };
        },
        width(e, from, to) {
            if (e.pointerType === 'pen' && e.pressure > 0) return (5 + e.pressure * 6) * this.scale;
            const speed = Math.hypot(to.x - from.x, to.y - from.y) / Math.max(to.t - from.t, 1);
            const target = Math.min(9.5, Math.max(6, 9.5 - speed * 1.6)) * this.scale;
            return from.w * 0.7 + target * 0.3;
        },
        start(e) {
            e.preventDefault();
            this.$refs.canvas.setPointerCapture(e.pointerId);
            this.drawing = true;
            if (e.pointerType !== 'mouse') this.freeze();
            const p = { ...this.point(e), w: 7.5 * this.scale };
            this.stroke = [p];
            this.strokes.push(this.stroke);
            this.dot(p);
        },
        move(e) {
            if (! this.drawing) return;
            const last = this.stroke[this.stroke.length - 1];
            const raw = this.point(e);
            if (Math.hypot(raw.x - last.x, raw.y - last.y) < 1.5) return;
            const p = { ...raw, w: this.width(e, last, raw) };
            this.stroke.push(p);
            this.segment(this.stroke.length > 2 ? this.stroke[this.stroke.length - 3] : null, last, p);
        },
        end() {
            if (! this.drawing) return;
            this.drawing = false;
            this.thaw();
            this.send();
        },
        /** While a finger is on the pad nothing around it scrolls: the popup, the page and the pad itself stay still. */
        freeze() {
            this.locked = [];
            for (let el = this.$refs.canvas.parentElement; el; el = el.parentElement) {
                const overflow = getComputedStyle(el).overflowY;
                if (el === document.body || el === document.documentElement || overflow === 'auto' || overflow === 'scroll') {
                    this.locked.push([el, el.style.overflow, el.style.overscrollBehavior]);
                    el.style.overflow = 'hidden';
                    el.style.overscrollBehavior = 'none';
                }
            }
        },
        thaw() {
            this.locked.forEach(([el, overflow, overscroll]) => { el.style.overflow = overflow; el.style.overscrollBehavior = overscroll; });
            this.locked = [];
        },
        /** The picture sent to the server: always 1200 × 400. A phone's taller pad is fitted by height and centred. */
        png() {
            const c = this.$refs.canvas;
            if (! this.narrow) return c.toDataURL('image/png');
            const out = document.createElement('canvas');
            out.width = 1200;
            out.height = 400;
            const w = c.width * (400 / c.height);
            out.getContext('2d').drawImage(c, (1200 - w) / 2, 0, w, 400);
            return out.toDataURL('image/png');
        },
        dot(p) {
            this.ctx.fillStyle = this.inks[this.ink];
            this.ctx.beginPath();
            this.ctx.arc(p.x, p.y, p.w / 2, 0, Math.PI * 2);
            this.ctx.fill();
        },
        /** One smoothed piece of the line: from the midpoint before $a to the midpoint after it, curving through $a. */
        segment(before, a, b) {
            const start = before ? { x: (before.x + a.x) / 2, y: (before.y + a.y) / 2 } : a;
            const mid = { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
            this.ctx.strokeStyle = this.inks[this.ink];
            this.ctx.lineWidth = (a.w + b.w) / 2;
            this.ctx.beginPath();
            this.ctx.moveTo(start.x, start.y);
            this.ctx.quadraticCurveTo(a.x, a.y, mid.x, mid.y);
            this.ctx.stroke();
        },
        redraw() {
            this.ctx.clearRect(0, 0, this.$refs.canvas.width, this.$refs.canvas.height);
            this.strokes.forEach((s) => {
                this.dot(s[0]);
                for (let i = 1; i < s.length; i++) this.segment(i > 1 ? s[i - 2] : null, s[i - 1], s[i]);
            });
        },
        choose(ink) {
            this.ink = ink;
            try { sessionStorage.setItem('oceo.signature.ink', ink); } catch (e) { /* storage blocked */ }
            this.redraw();
            if (this.strokes.length) this.send();
        },
        send() {
            $wire.set(@js($model), this.png(), false);
        },
        clear() {
            this.ctx.clearRect(0, 0, this.$refs.canvas.width, this.$refs.canvas.height);
            this.strokes = [];
            this.stroke = null;
            $wire.set(@js($model), '', false);
        },
    }"
    class="space-y-1.5">
    <div class="flex items-center justify-between gap-2">
        <span class="text-[12px] font-semibold text-slate-600">Ink</span>
        <div class="inline-flex items-center gap-1.5" role="radiogroup" aria-label="Ink colour">
            <button type="button" role="radio" :aria-checked="ink === 'black'" @click="choose('black')" :class="ink === 'black' ? 'border-emerald-500 ring-2 ring-emerald-500/20 bg-white' : 'border-slate-200 bg-slate-50 hover:border-slate-300'" class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-[12px] font-medium text-slate-700 transition-all">
                <span class="w-3 h-3 rounded-full bg-[#111111]" aria-hidden="true"></span>Black
            </button>
            <button type="button" role="radio" :aria-checked="ink === 'blue'" @click="choose('blue')" :class="ink === 'blue' ? 'border-emerald-500 ring-2 ring-emerald-500/20 bg-white' : 'border-slate-200 bg-slate-50 hover:border-slate-300'" class="inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-[12px] font-medium text-slate-700 transition-all">
                <span class="w-3 h-3 rounded-full bg-[#1d3a9e]" aria-hidden="true"></span>Blue
            </button>
        </div>
    </div>
    <div class="relative rounded-lg border-2 border-dashed border-slate-300 bg-white">
        <canvas id="{{ $id }}" x-ref="canvas" width="{{ \App\Services\SignatureRegistry::WIDTH }}" height="{{ \App\Services\SignatureRegistry::HEIGHT }}"
            class="block w-full touch-none cursor-crosshair rounded-lg select-none"
            style="aspect-ratio: 3 / 1; touch-action: none; overscroll-behavior: contain; -webkit-user-select: none; -webkit-touch-callout: none;"
            aria-label="Signature pad: draw your signature"
            @pointerdown="start($event)" @pointermove="move($event)" @pointerup="end()" @pointercancel="end()" @pointerleave="end()"
            @touchstart.prevent @touchmove.prevent @contextmenu.prevent></canvas>
        <div class="pointer-events-none absolute left-6 right-6 bottom-[22%] border-b border-slate-200"></div>
        <p x-show="strokes.length === 0" class="pointer-events-none absolute inset-0 flex items-center justify-center px-4 text-center text-[13px] text-slate-400">Sign here with your mouse, finger or pen</p>
    </div>
    <div class="flex items-center justify-between">
        <p class="text-[11px] text-slate-400">Sign as you do on paper, across the pad.</p>
        <button type="button" @click="clear()" class="{{ Ui::BTN_TINT }}"><i class="fa-solid fa-eraser text-[9px]"></i>Clear</button>
    </div>
</div>
