/**
 * PaintClarity Color Visualizer.
 *
 * Recolors a surface in a customer's photo while keeping the photo's own
 * shading, grain and texture. Everything here is local canvas work: the
 * three selection tools, the recolor, the compare and the PNG. There is
 * no network call and no configuration, and no pixel of a customer's
 * photo leaves the browser.
 *
 * Three ways to select, all of which can be mixed on one surface:
 *   connected  a fill that spreads from the click and stops at edges
 *   similar    every matching area in the photo, connected or not
 *   rect       drag a box; shift-drag adds one, alt-drag cuts one out
 */
(function () {
	'use strict';

	var root = document.getElementById('poVis');
	if (!root) { return; }

	/* ================= state ================= */
	var W = 0, H = 0;                 // working pixel size
	var baseData = null;              // Uint8ClampedArray, original pixels
	var surfaces = [];                // [{ id, type, hex, product, mask }]
	var activeId = null;
	/* The ids of the list row the painter last clicked. The list groups
	   identical surfaces into one row, so an edit has to reach every
	   member of that row or the row silently splits under them. Cleared
	   whenever a fresh click makes a new surface. */
	var pickedIds = [];
	var nextId = 1;
	var showingOriginal = false;
	var hideOutline = false;   // true while printing, see the beforeprint hook
	var selMode = 'connected';

	var view = document.getElementById('poVisView');
	var vctx = view.getContext('2d', { willReadFrequently: true });
	var work = document.createElement('canvas');
	var wctx = work.getContext('2d', { willReadFrequently: true });

	function $(id) { return document.getElementById(id); }

	var els = {
		wheel: $('poVisWheel'),
		wheelDot: $('poVisWheelDot'),
		light: $('poVisLight'),
		lightVal: $('poVisLightVal'),
		hex: $('poVisHex'),
		swatch: $('poVisSwatch'),
		product: $('poVisProduct'),
		surfType: $('poVisType'),
		tol: $('poVisTol'),
		tolVal: $('poVisTolVal'),
		tex: $('poVisTex'),
		texVal: $('poVisTexVal'),
		surfList: $('poVisList'),
		hint: $('poVisHint'),
		stageNote: $('poVisNote'),
		btnPng: $('poVisPng'),
		btnUndo: $('poVisUndo'),
		stage: $('poVisStage'),
		band: $('poVisBand'),
		tolRow: $('poVisTolRow'),
		sheetFor: $('poVisSheetFor'),
		sheetForWrap: $('poVisSheetForWrap'),
		forInput: $('poVisFor'),
		wheelToggle: $('poVisWheelToggle'),
		wheelBox: $('poVisWheelBox')
	};

	/* current color, kept as HSL so the wheel and the sliders agree */
	var cur = { h: 38, s: 0.22, l: 0.62 };

	/* ================= color maths ================= */
	function hslToRgb(h, s, l) {
		h = ((h % 360) + 360) % 360 / 360;
		if (s <= 0) { var v = Math.round(l * 255); return [v, v, v]; }
		var q = l < 0.5 ? l * (1 + s) : l + s - l * s;
		var p = 2 * l - q;
		function hue(t) {
			if (t < 0) { t += 1; }
			if (t > 1) { t -= 1; }
			if (t < 1 / 6) { return p + (q - p) * 6 * t; }
			if (t < 1 / 2) { return q; }
			if (t < 2 / 3) { return p + (q - p) * (2 / 3 - t) * 6; }
			return p;
		}
		return [
			Math.round(hue(h + 1 / 3) * 255),
			Math.round(hue(h) * 255),
			Math.round(hue(h - 1 / 3) * 255)
		];
	}

	function rgbToHsl(r, g, b) {
		r /= 255; g /= 255; b /= 255;
		var mx = Math.max(r, g, b), mn = Math.min(r, g, b), d = mx - mn;
		var l = (mx + mn) / 2, h = 0, s = 0;
		if (d) {
			s = l > 0.5 ? d / (2 - mx - mn) : d / (mx + mn);
			if (mx === r) { h = (g - b) / d + (g < b ? 6 : 0); }
			else if (mx === g) { h = (b - r) / d + 2; }
			else { h = (r - g) / d + 4; }
			h *= 60;
		}
		return { h: h, s: s, l: l };
	}

	function toHex(r, g, b) {
		return '#' + [r, g, b].map(function (v) {
			return ('0' + Math.max(0, Math.min(255, Math.round(v))).toString(16)).slice(-2);
		}).join('').toUpperCase();
	}

	function parseHex(str) {
		var m = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(String(str).trim());
		if (!m) { return null; }
		var h = m[1];
		if (h.length === 3) { h = h[0] + h[0] + h[1] + h[1] + h[2] + h[2]; }
		return [parseInt(h.slice(0, 2), 16), parseInt(h.slice(2, 4), 16), parseInt(h.slice(4, 6), 16)];
	}

	/* Perceptual-ish luma on sRGB. Good enough, and it is what the eye
	   reads as "how light is this patch of wall". */
	function luma(r, g, b) { return (0.299 * r + 0.587 * g + 0.114 * b) / 255; }

	function curRgb() { return hslToRgb(cur.h, cur.s, cur.l); }
	function curHex() { var c = curRgb(); return toHex(c[0], c[1], c[2]); }

	/* ================= the color wheel ================= */
	function drawWheel() {
		var c = els.wheel, ctx = c.getContext('2d');
		var size = c.width, rad = size / 2, img = ctx.createImageData(size, size);
		var d = img.data;
		for (var y = 0; y < size; y++) {
			for (var x = 0; x < size; x++) {
				var dx = x - rad + 0.5, dy = y - rad + 0.5;
				var dist = Math.sqrt(dx * dx + dy * dy);
				var i = (y * size + x) * 4;
				if (dist > rad) { d[i + 3] = 0; continue; }
				var ang = Math.atan2(dy, dx) * 180 / Math.PI + 90;
				var rgb = hslToRgb(ang, Math.min(1, dist / (rad - 1)), cur.l);
				d[i] = rgb[0]; d[i + 1] = rgb[1]; d[i + 2] = rgb[2];
				/* feather the rim so the circle is not aliased */
				d[i + 3] = dist > rad - 1.5 ? Math.round(255 * (rad - dist) / 1.5) : 255;
			}
		}
		ctx.putImageData(img, 0, 0);
		placeDot();
	}

	function placeDot() {
		var size = els.wheel.clientWidth || els.wheel.width;
		var rad = size / 2;
		var ang = (cur.h - 90) * Math.PI / 180;
		var r = cur.s * (rad - 1);
		els.wheelDot.style.left = (rad + Math.cos(ang) * r) + 'px';
		els.wheelDot.style.top = (rad + Math.sin(ang) * r) + 'px';
		els.wheelDot.style.background = curHex();
	}

	function wheelPick(ev) {
		var r = els.wheel.getBoundingClientRect();
		var pt = ev.touches ? ev.touches[0] : ev;
		var dx = pt.clientX - r.left - r.width / 2;
		var dy = pt.clientY - r.top - r.height / 2;
		var rad = r.width / 2;
		var dist = Math.min(Math.sqrt(dx * dx + dy * dy), rad - 1);
		cur.h = (Math.atan2(dy, dx) * 180 / Math.PI + 90 + 360) % 360;
		cur.s = Math.max(0, Math.min(1, dist / (rad - 1)));
		syncColor(true);
	}

	/* ================= color to UI sync ================= */
	function syncColor(fromWheel) {
		var hx = curHex();
		els.swatch.style.background = hx;
		if (document.activeElement !== els.hex) { els.hex.value = hx; }
		els.lightVal.textContent = Math.round(cur.l * 100) + '%';
		if (els.light.value !== String(Math.round(cur.l * 100))) {
			els.light.value = Math.round(cur.l * 100);
		}
		placeDot();
		if (!fromWheel) { drawWheel(); }
		var a = active();
		if (a) {
			edited().forEach(function (q) { q.hex = hx; q.product = els.product.value; });
			renderList(); render();
		}
	}

	/* One surface normally, or the whole grouped row when the painter
	   picked one. Falls back to the active surface if the group has been
	   emptied out from under it. */
	function edited() {
		var a = active();
		if (!a) { return []; }
		if (pickedIds.length > 1) {
			var live = surfaces.filter(function (q) { return pickedIds.indexOf(q.id) >= 0; });
			if (live.length) { return live; }
		}
		return [a];
	}

	/* ================= selection ================= */

	/* Where each mode starts. A connected fill only has to cross one
	   surface, so it can afford to be strict; "similar" is matching
	   against one seed colour across the whole frame and needs more room
	   for the spread a raking sun puts across a wall. The slider still
	   wins the moment the painter touches it. */
	var MODE_TOL = { connected: 32, similar: 46 };

	/* Once the painter has moved the tolerance slider it is theirs. Find
	   surfaces and the mode buttons stop overriding it, because someone who
	   has just dialled in 60 on a washed-out photo does not want a button
	   quietly putting it back to 32. Until then the mode default applies. */
	var tolTouched = false;

	/* mode is passed rather than read off the UI, so a rebuild can replay a
	   seed in the mode it was originally made in even if the painter has
	   since switched the buttons. */
	function selectAt(sx, sy, tol, mode) {
		return (mode || selMode) === 'similar' ? similarSelect(sx, sy, tol) : floodSelect(sx, sy, tol);
	}

	/* The share of the frame one surface may plausibly take before the
	   selection is treated as having run away.
	
	   0.40 is measured, not picked. On the interior tile shot the wall/floor
	   trade-off has a very sharp knee: at tolerance 32 the fill keeps 94 per
	   cent of the wall but takes 34 per cent of the floor with it, and at 15
	   it still keeps 91 per cent of the wall and takes 0.1 per cent of the
	   floor. Two points of wall for the whole floor. A cap of 0.50 stopped
	   one step too early and left 9 per cent of the floor painted; 0.40
	   walks one more step and clears it, while leaving every exterior wall
	   click in the test set (15 to 25 per cent) completely alone.
	
	   It fails in the safe direction. A genuine close-up of one large wall
	   can trip it and come back tighter than it needed to be, which is one
	   drag of the slider to undo and is said out loud in the hint. The other
	   way round, a painter shows a customer a render with the driveway
	   painted. */
	var RUNAWAY_CAP = 0.40;
	var RUNAWAY_STEPS = 3;

	function coverage(mask) {
		var n = 0, N = W * H;
		for (var p = 0; p < N; p++) { if (mask[p] >= 128) { n++; } }
		return n / N;
	}

	/* Select, and if the result swallows the photo, tighten and try again.
	
	   WHY (2026-09-15, Mike's interior tile shot). A white wall, a white
	   ceiling and a pale grey tile floor are all within tolerance of each
	   other, so a fill that starts on the wall walks straight across the
	   skirting and out over the floor. Measured on that photo it took 61
	   per cent of the frame with a fifth of the floor in it. Stepping the
	   tolerance down to 22 brought it to 46 per cent with the floor gone.
	
	   The cap only bites when something has gone wrong: on the two
	   exterior photos the same wall click lands at 15 and 19 per cent and
	   is left exactly alone. It is a guard, not a policy, so it never
	   makes a good selection worse. */
	function selectGuarded(sx, sy, tol, mode) {
		var used = tol;
		var mask = selectAt(sx, sy, used, mode);
		var tightened = false;
		for (var i = 0; i < RUNAWAY_STEPS && coverage(mask) > RUNAWAY_CAP; i++) {
			var next = Math.max(6, Math.round(used * 0.7));
			if (next === used) { break; }
			used = next;
			mask = selectAt(sx, sy, used, mode);
			tightened = true;
		}
		return { mask: mask, tol: used, tightened: tightened };
	}

	/* ================= re-selecting an existing surface =================
	   A surface remembers the points it was built from, not just the mask
	   those points produced, so the tolerance slider can rebuild it in
	   place instead of the painter having to delete it and click again.
	   Shift-click adds a seed to the same surface, so they all replay. */
	function rebuildSurface(surf, tol) {
		if (!surf || !surf.seeds || !surf.seeds.length) { return; }
		var N = W * H;
		var out = new Uint8Array(N);
		var p, i, v;
		for (i = 0; i < surf.seeds.length; i++) {
			var sd = surf.seeds[i];
			/* No runaway guard here on purpose. The guard is for a blind
			   first click; once the painter has the photo in front of them
			   and a hand on the slider, the number they choose is the
			   number they get. */
			var m = (sd.kind === 'rect')
				? rectSelect(sd.x0, sd.y0, sd.x1, sd.y1)
				: selectAt(sd.x, sd.y, tol, sd.mode);
			if (sd.op === 'cut') {
				for (p = 0; p < N; p++) {
					v = out[p] - m[p];
					out[p] = v < 0 ? 0 : v;
				}
			} else {
				for (p = 0; p < N; p++) { if (m[p] > out[p]) { out[p] = m[p]; } }
			}
		}
		surf.mask = out;
		surf.tol = tol;
	}

	/* A rebuild on a full-size photo is tens of milliseconds of real work,
	   which is far slower than a slider emits input events. Running one at a
	   time and keeping only the LATEST pending value means the drag never
	   queues up a backlog it then has to grind through after the painter has
	   stopped moving. It self-throttles to whatever the machine can do. */
	var tolPending = null, tolRunning = false;

	function scheduleRebuild(tol) {
		tolPending = tol;
		if (tolRunning) { return; }
		tolRunning = true;
		view.classList.add('is-busy');
		var step = function () {
			var t = tolPending;
			tolPending = null;
			rebuildSurface(active(), t);
			render();
			if (tolPending !== null) {
				setTimeout(step, 0);
			} else {
				tolRunning = false;
				view.classList.remove('is-busy');
			}
		};
		setTimeout(step, 0);
	}

	/* One place that moves the slider and its readout together. */
	/* bumped: the guard moved this, the painter did not. Flash it once so the
	   number and the hint explaining it are visibly the same event. */
	function showTol(v, bumped) {
		els.tol.value = v;
		els.tolVal.textContent = String(v);
		if (!bumped) { return; }
		els.tolVal.classList.remove('is-bumped');
		/* reading offsetWidth restarts the animation when the guard fires
		   twice in a row, which it does on a washed-out photo */
		void els.tolVal.offsetWidth;
		els.tolVal.classList.add('is-bumped');
	}

	/* Every pixel in the photo close to the one clicked, connected or not.
	   Brick forces this: a flood fill from one brick face stops dead at the
	   mortar, so a click gets one brick out of two hundred. It also fixes
	   the interior case where a sofa cuts one wall into several patches. */
	function similarSelect(sx, sy, tol) {
		var mask = new Uint8Array(W * H);
		var i0 = (sy * W + sx) * 4;
		var r0 = baseData[i0], g0 = baseData[i0 + 1], b0 = baseData[i0 + 2];
		var lim = tol * tol;
		for (var p = 0; p < W * H; p++) {
			var i = p * 4;
			var dr = baseData[i] - r0, dg = baseData[i + 1] - g0, db = baseData[i + 2] - b0;
			if ((dr * dr * 0.30 + dg * dg * 0.59 + db * db * 0.11) <= lim) { mask[p] = 255; }
		}
		/* A light feather only. The aggressive close used for a connected
		   fill would bleed this mask across the mortar joints, which is the
		   one thing brick must not do. The speckle a light feather leaves
		   behind is dealt with by prune() instead, which removes flecks
		   without ever growing the mask. */
		return prune(feather(mask, 1), sx, sy);
	}

	function floodSelect(sx, sy, tol) {
		var mask = new Uint8Array(W * H);
		var seen = new Uint8Array(W * H);
		var stack = new Int32Array(W * H);
		var sp = 0;
		var start = sy * W + sx;
		var i0 = start * 4;
		var r0 = baseData[i0], g0 = baseData[i0 + 1], b0 = baseData[i0 + 2];
		var lim = tol * tol;
		stack[sp++] = start;
		seen[start] = 1;
		while (sp > 0) {
			var p = stack[--sp];
			var i = p * 4;
			var dr = baseData[i] - r0, dg = baseData[i + 1] - g0, db = baseData[i + 2] - b0;
			/* weight the channels the way the eye does, so a change in green
			   counts for more than the same change in blue */
			var dist = (dr * dr * 0.30 + dg * dg * 0.59 + db * db * 0.11);
			if (dist > lim) { continue; }
			mask[p] = 255;
			var x = p % W, y = (p - x) / W, n;
			if (x > 0)     { n = p - 1; if (!seen[n]) { seen[n] = 1; stack[sp++] = n; } }
			if (x < W - 1) { n = p + 1; if (!seen[n]) { seen[n] = 1; stack[sp++] = n; } }
			if (y > 0)     { n = p - W; if (!seen[n]) { seen[n] = 1; stack[sp++] = n; } }
			if (y < H - 1) { n = p + W; if (!seen[n]) { seen[n] = 1; stack[sp++] = n; } }
		}
		/* Connected by construction, but the feather and close can pinch a
		   thin neck and leave islands adrift, so this gets pruned too. */
		return prune(close(feather(mask, 3)), sx, sy);
	}

	/* Remap a blurred mask so speckle holes inside a surface fill in and
	   only the real boundary stays soft. Without this, every grain fleck
	   the tolerance rejected shows through the recolor as a light dot. */
	function close(mask) {
		for (var p = 0; p < mask.length; p++) {
			var v = (mask[p] - 90) * 255 / 70;
			mask[p] = v < 0 ? 0 : v > 255 ? 255 : v;
		}
		return mask;
	}

	/* Drop the connected regions that are too small to be a surface.
	
	   WHY THIS EXISTS (2026-09-15, three real job photos from Mike). The
	   drawn test samples had even, uniform grain, so a selection came back
	   as one clean region and this problem never appeared. A photograph
	   does not behave like that: sunlit leaves, a highlight on a ladder
	   rung, a strip of dry grass and a drop cloth all measure within
	   tolerance of a cream wall, so the mask came back as the wall plus
	   several hundred specks. Measured on those photos, "similar color"
	   produced between 183 and 1,177 separate regions, of which 85 to 97
	   per cent were single flecks, and the render outlined every one of
	   them in marker pink. After this: between 1 and 9.
	
	   A paintable surface is a big region and a fleck is not, so the floor
	   is relative to the biggest region found rather than an absolute
	   pixel count, which keeps it honest on a tight shot and a wide one
	   alike. The biggest region and the one actually clicked are always
	   kept, so this can never hand back an empty selection. */
	function prune(mask, seedX, seedY) {
		var N = W * H;
		var lab = new Int32Array(N);
		var stack = new Int32Array(N);
		var sizes = [];
		var p, s, sp, id, x, y, q, n;

		for (p = 0; p < N; p++) { lab[p] = -1; }

		for (s = 0; s < N; s++) {
			if (mask[s] < 128 || lab[s] !== -1) { continue; }
			id = sizes.length; n = 0; sp = 0;
			stack[sp++] = s; lab[s] = id;
			while (sp > 0) {
				p = stack[--sp]; n++;
				x = p % W; y = (p - x) / W;
				if (x > 0)     { q = p - 1; if (lab[q] === -1 && mask[q] >= 128) { lab[q] = id; stack[sp++] = q; } }
				if (x < W - 1) { q = p + 1; if (lab[q] === -1 && mask[q] >= 128) { lab[q] = id; stack[sp++] = q; } }
				if (y > 0)     { q = p - W; if (lab[q] === -1 && mask[q] >= 128) { lab[q] = id; stack[sp++] = q; } }
				if (y < H - 1) { q = p + W; if (lab[q] === -1 && mask[q] >= 128) { lab[q] = id; stack[sp++] = q; } }
			}
			sizes.push(n);
		}

		if (sizes.length < 2) { return mask; }

		var biggest = 0, biggestId = 0;
		for (id = 0; id < sizes.length; id++) {
			if (sizes[id] > biggest) { biggest = sizes[id]; biggestId = id; }
		}
		var floor = Math.max(64, biggest * 0.02);

		var keep = new Uint8Array(sizes.length);
		for (id = 0; id < sizes.length; id++) { keep[id] = sizes[id] >= floor ? 1 : 0; }
		keep[biggestId] = 1;
		if (seedX >= 0 && seedY >= 0) {
			var seedId = lab[seedY * W + seedX];
			if (seedId >= 0) { keep[seedId] = 1; }
		}

		/* Grow the kept area by the feather radius before masking, so a
		   region that stays keeps its soft edge and one that goes takes its
		   halo with it instead of leaving a faint tint behind. */
		var field = new Uint8Array(N);
		for (p = 0; p < N; p++) { field[p] = (lab[p] >= 0 && keep[lab[p]]) ? 255 : 0; }
		field = dilate(field, 3);

		var out = new Uint8Array(N);
		for (p = 0; p < N; p++) { out[p] = field[p] ? mask[p] : 0; }
		return out;
	}

	/* Separable max filter, the grow half of the pair above. */
	function dilate(field, radius) {
		var tmp = new Uint8Array(W * H), out = new Uint8Array(W * H);
		var x, y, k, v, n;
		for (y = 0; y < H; y++) {
			for (x = 0; x < W; x++) {
				v = 0;
				for (k = -radius; k <= radius; k++) {
					n = Math.min(W - 1, Math.max(0, x + k));
					if (field[y * W + n] > v) { v = field[y * W + n]; }
				}
				tmp[y * W + x] = v;
			}
		}
		for (x = 0; x < W; x++) {
			for (y = 0; y < H; y++) {
				v = 0;
				for (k = -radius; k <= radius; k++) {
					n = Math.min(H - 1, Math.max(0, y + k));
					if (tmp[n * W + x] > v) { v = tmp[n * W + x]; }
				}
				out[y * W + x] = v;
			}
		}
		return out;
	}

	/* Separable box blur on the mask so the recolor does not leave a
	   staircase edge where the selection stopped. */
	function feather(mask, radius) {
		var tmp = new Uint8Array(W * H), out = new Uint8Array(W * H);
		var span = radius * 2 + 1, x, y, sum;
		for (y = 0; y < H; y++) {
			sum = 0;
			for (x = -radius; x <= radius; x++) { sum += mask[y * W + Math.min(W - 1, Math.max(0, x))]; }
			for (x = 0; x < W; x++) {
				tmp[y * W + x] = sum / span;
				sum -= mask[y * W + Math.min(W - 1, Math.max(0, x - radius))];
				sum += mask[y * W + Math.min(W - 1, Math.max(0, x + radius + 1))];
			}
		}
		for (x = 0; x < W; x++) {
			sum = 0;
			for (y = -radius; y <= radius; y++) { sum += tmp[Math.min(H - 1, Math.max(0, y)) * W + x]; }
			for (y = 0; y < H; y++) {
				out[y * W + x] = sum / span;
				sum -= tmp[Math.min(H - 1, Math.max(0, y - radius)) * W + x];
				sum += tmp[Math.min(H - 1, Math.max(0, y + radius + 1)) * W + x];
			}
		}
		return out;
	}

	/* Everything inside a dragged box, whatever colour it is.
	
	   The fills are clever and that is exactly their problem on a big flat
	   wall under a raking sun: the painter ends up nudging a slider and
	   shift-clicking corners to chase a surface they can see perfectly
	   well. A box takes the whole thing in one drag and asks nothing.
	   Feathered by 2 so the edge blends instead of looking pasted on, and
	   with no tolerance involved at all, which is why the slider greys out
	   in this mode. */
	function rectSelect(x0, y0, x1, y1) {
		var mask = new Uint8Array(W * H);
		var xa = Math.max(0, Math.min(x0, x1)), xb = Math.min(W - 1, Math.max(x0, x1));
		var ya = Math.max(0, Math.min(y0, y1)), yb = Math.min(H - 1, Math.max(y0, y1));
		for (var y = ya; y <= yb; y++) {
			var row = y * W;
			for (var x = xa; x <= xb; x++) { mask[row + x] = 255; }
		}
		return feather(mask, 2);
	}

	/* ================= the recolor ================= */
	function applySurface(out, surf, strength) {
		var mask = surf.mask, rgb = parseHex(surf.hex) || [180, 180, 180];
		var hsl = rgbToHsl(rgb[0], rgb[1], rgb[2]);
		var n = 0, sum = 0, p, i, a;

		for (p = 0; p < W * H; p++) {
			a = mask[p];
			if (!a) { continue; }
			i = p * 4;
			sum += luma(baseData[i], baseData[i + 1], baseData[i + 2]) * (a / 255);
			n += a / 255;
		}
		if (!n) { return; }
		var meanL = sum / n;

		for (p = 0; p < W * H; p++) {
			a = mask[p];
			if (!a) { continue; }
			i = p * 4;
			var srcL = luma(baseData[i], baseData[i + 1], baseData[i + 2]);
			/* the whole trick: keep the DEVIATION from the surface's own mean,
			   not the absolute lightness, so a dark wall can go white and still
			   carry its shadows */
			var L = hsl.l + (srcL - meanL) * strength;
			L = L < 0 ? 0 : L > 1 ? 1 : L;
			/* pull saturation back near black and white, or shadows go neon */
			var t = Math.abs(L * 2 - 1);
			var s = hsl.s * (1 - t * t * 0.38);
			var c = hslToRgb(hsl.h, s, L);
			var f = a / 255, g = 1 - f;
			out[i]     = out[i]     * g + c[0] * f;
			out[i + 1] = out[i + 1] * g + c[1] * f;
			out[i + 2] = out[i + 2] * g + c[2] * f;
		}
	}

	function render() {
		if (!baseData) { return; }
		var img = vctx.createImageData(W, H);
		img.data.set(baseData);
		if (!showingOriginal) {
			var strength = parseInt(els.tex.value, 10) / 100;
			for (var k = 0; k < surfaces.length; k++) { applySurface(img.data, surfaces[k], strength); }
		}
		vctx.putImageData(img, 0, 0);
		if (!showingOriginal && !hideOutline) { outlineActive(); }
	}

	/* A dashed outline in a color no wall is ever painted, so the
	   selection edge is never mistaken for part of the render. */
	function outlineActive() {
		var a = active();
		if (!a) { return; }
		var m = a.mask, edge = [];
		for (var y = 1; y < H - 1; y += 1) {
			for (var x = 1; x < W - 1; x += 1) {
				var p = y * W + x;
				if (m[p] < 128) { continue; }
				if (m[p - 1] < 128 || m[p + 1] < 128 || m[p - W] < 128 || m[p + W] < 128) { edge.push(x, y); }
			}
		}
		vctx.save();
		vctx.fillStyle = '#E6007E';
		for (var i = 0; i < edge.length; i += 2) {
			if ((edge[i] + edge[i + 1]) % 10 < 5) { vctx.fillRect(edge[i], edge[i + 1], 1.4, 1.4); }
		}
		vctx.restore();
	}

	/* ================= surfaces list ================= */
	function active() {
		for (var i = 0; i < surfaces.length; i++) { if (surfaces[i].id === activeId) { return surfaces[i]; } }
		return null;
	}

	/* Rows are GROUPED by surface type, color and paint code. Five plain
	   clicks across one stucco elevation are five surfaces in the data and
	   ONE surface to the customer, and the ungrouped list put five identical
	   lines on the sheet the painter hands over. The data model is untouched:
	   this is a display grouping plus pickedIds, which keeps an edit applying
	   to the whole group the painter clicked instead of one patch of it. */
	function groupKey(s) {
		return s.type + '\u0000' + s.hex + '\u0000' + (s.product || '');
	}

	function renderList() {
		var box = els.surfList;
		box.innerHTML = '';
		if (!surfaces.length) {
			var p = document.createElement('p');
			p.className = 'po-vis-empty';
			p.textContent = 'Nothing selected yet.';
			box.appendChild(p);
			return;
		}

		var groups = [], byKey = {};
		surfaces.forEach(function (s) {
			var k = groupKey(s);
			if (!byKey[k]) { byKey[k] = { items: [] }; groups.push(byKey[k]); }
			byKey[k].items.push(s);
		});

		groups.forEach(function (g) {
			/* the inspector follows the NEWEST member, which is the patch the
			   painter just put down and therefore the one they mean */
			var s = g.items[g.items.length - 1];
			var n = g.items.length;
			var ids = g.items.map(function (q) { return q.id; });
			var isActive = ids.indexOf(activeId) >= 0;

			var row = document.createElement('div');
			row.className = 'po-vis-surf' + (isActive ? ' is-active' : '');
			row.setAttribute('role', 'button');
			row.tabIndex = 0;

			var chip = document.createElement('span');
			chip.className = 'po-vis-chip';
			chip.style.background = s.hex;

			var meta = document.createElement('span');
			meta.className = 'po-vis-meta';
			var nm = document.createElement('span');
			nm.className = 'po-vis-nm';
			nm.textContent = s.type;
			/* Three spans rather than one string: on paper these become the
			   columns of the color table, and the PAINT CODE leads, because
			   that is the only part of the line a customer or a paint desk
			   can act on. A hex is for the screen. */
			var sub = document.createElement('span');
			sub.className = 'po-vis-sub';
			if (s.product) {
				var code = document.createElement('span');
				code.className = 'po-vis-code';
				code.textContent = s.product;
				sub.appendChild(code);
			}
			var hx = document.createElement('span');
			hx.className = 'po-vis-hexval';
			hx.textContent = s.hex;
			sub.appendChild(hx);
			if (n > 1) {
				var ar = document.createElement('span');
				ar.className = 'po-vis-areas';
				ar.textContent = n + ' areas';
				sub.appendChild(ar);
			}
			meta.appendChild(nm);
			meta.appendChild(sub);

			var kill = document.createElement('button');
			kill.className = 'po-vis-kill';
			kill.type = 'button';
			kill.textContent = '\u00d7';
			/* the row IS the group, so the x clears the group. Said out loud
			   on the control rather than left to be discovered. */
			var killLab = n > 1 ? 'Remove ' + s.type + ', all ' + n + ' areas' : 'Remove ' + s.type;
			kill.setAttribute('aria-label', killLab);
			kill.title = killLab;
			kill.addEventListener('click', function (e) {
				e.stopPropagation();
				surfaces = surfaces.filter(function (q) { return ids.indexOf(q.id) < 0; });
				pickedIds = [];
				if (ids.indexOf(activeId) >= 0) {
					activeId = surfaces.length ? surfaces[surfaces.length - 1].id : null;
				}
				renderList(); render(); updateUndo();
			});

			function pick() {
				activeId = s.id;
				pickedIds = ids;
				els.surfType.value = s.type;
				els.product.value = s.product || '';
				/* the slider follows the surface, so it always reads as the
				   tolerance this one was actually cut at */
				if (s.tol) { showTol(s.tol); }
				if (s.seeds && s.seeds.length) {
					var last = s.seeds[s.seeds.length - 1];
					setMode(last.kind === 'rect' ? 'rect' : last.mode);
				}
				var rgb = parseHex(s.hex);
				if (rgb) { cur = rgbToHsl(rgb[0], rgb[1], rgb[2]); }
				syncColor(false);
				renderList(); render();
			}
			row.addEventListener('click', pick);
			row.addEventListener('keydown', function (e) {
				if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); }
			});

			row.appendChild(chip);
			row.appendChild(meta);
			row.appendChild(kill);
			box.appendChild(row);
		});
	}

	function updateUndo() { els.btnUndo.disabled = surfaces.length === 0; }

	/* ================= image loading ================= */
	var MAXDIM = 1400;
	var lastFile = null;   // the File itself, so the AI call posts the original

	function setImage(src, note, startHint) {
		startHint = startHint || 'Click the surface you want to paint.';
		var img = new Image();
		img.onload = function () {
			var sc = Math.min(1, MAXDIM / Math.max(img.width, img.height));
			W = Math.round(img.width * sc);
			H = Math.round(img.height * sc);
			work.width = W; work.height = H;
			view.width = W; view.height = H;
			wctx.clearRect(0, 0, W, H);
			wctx.drawImage(img, 0, 0, W, H);
			baseData = wctx.getImageData(0, 0, W, H).data;
			surfaces = []; activeId = null; showBrushPanel();
			els.stage.classList.remove('is-empty');
			// With a photo in, the stage is the painting surface rather than a
			// file picker, so the toolbar regains the only way to swap.
			var loadBtn = $('poVisLoad');
			if (loadBtn) { loadBtn.hidden = false; }
			els.stageNote.textContent = note;
			els.hint.innerHTML = '<b>' + startHint + '</b> Shift-click adds another patch to the same ' +
				'surface, and raising the tolerance spreads it further. For a big flat wall, switch to ' +
				'Box and drag a rectangle over the whole thing instead.';
			renderList(); render(); updateUndo();
		};
		img.onerror = function () {
			els.hint.innerHTML = '<b>That file would not open as a photo.</b> Try a JPG, PNG or WebP.';
		};
		img.src = src;
	}

	/* ================= interaction ================= */
	/* Canvas pixel under a pointer event, clamped to the image. */
	function canvasPoint(ev) {
		var r = view.getBoundingClientRect();
		return {
			x: Math.max(0, Math.min(W - 1, Math.floor((ev.clientX - r.left) * (W / r.width)))),
			y: Math.max(0, Math.min(H - 1, Math.floor((ev.clientY - r.top) * (H / r.height))))
		};
	}

	/* On-screen stand-in for Shift (add) and Alt (take away), see the
	   markup note on #poVisBrushPanel. A held key still wins. */
	var brush = 'new';
	var BRUSH_BTN = { 'new': 'poVisBrushNew', add: 'poVisBrushAdd', cut: 'poVisBrushCut' };
	function setBrush(b) {
		brush = b;
		Object.keys(BRUSH_BTN).forEach(function (k) {
			var el = $(BRUSH_BTN[k]);
			if (!el) { return; }
			el.classList.toggle('is-on', k === b);
			el.setAttribute('aria-checked', k === b ? 'true' : 'false');
		});
	}
	Object.keys(BRUSH_BTN).forEach(function (k) {
		var el = $(BRUSH_BTN[k]);
		if (el) { el.addEventListener('click', function () { setBrush(k); }); }
	});
	function showBrushPanel() {
		var pnl = $('poVisBrushPanel');
		if (pnl) { pnl.hidden = !surfaces.length; }
		if (!surfaces.length) { setBrush('new'); }
	}
	function wantAdd(ev) { return !!(ev.shiftKey || (!ev.altKey && brush === 'add')); }
	function wantCut(ev) { return !!(ev.altKey || (!ev.shiftKey && brush === 'cut')); }

	view.addEventListener('click', function (ev) {
		if (!baseData || selMode === 'rect') { return; }
		var r = view.getBoundingClientRect();
		var x = Math.floor((ev.clientX - r.left) * (W / r.width));
		var y = Math.floor((ev.clientY - r.top) * (H / r.height));
		if (x < 0 || y < 0 || x >= W || y >= H) { return; }

		view.classList.add('is-busy');
		var found = selectGuarded(x, y, parseInt(els.tol.value, 10));
		var mask = found.mask;
		if (found.tightened) { showTol(found.tol, true); }

		var a = active();
		if (wantCut(ev) && a) {
			/* take the tapped region OUT of the selected surface */
			for (var q = 0; q < W * H; q++) { if (mask[q]) { a.mask[q] = 0; } }
			a.seeds.push({ op: 'cut', kind: 'point', x: x, y: y, mode: selMode });
			view.classList.remove('is-busy');
			els.hint.innerHTML = '<b>Taken away.</b> Tap another part that should not be painted, or switch back to Add to it or New surface.';
			renderList(); render(); updateUndo(); showBrushPanel();
			return;
		}
		if (wantAdd(ev) && a) {
			for (var p = 0; p < W * H; p++) { if (mask[p] > a.mask[p]) { a.mask[p] = mask[p]; } }
			a.seeds.push({ op: 'add', kind: 'point', x: x, y: y, mode: selMode });
			a.tol = found.tol;
		} else {
			var s = {
				id: nextId++,
				type: els.surfType.value,
				hex: curHex(),
				product: els.product.value,
				mask: mask,
				/* the points this surface was built from, so the tolerance
				   slider can rebuild it later without a fresh click */
				seeds: [{ op: 'add', kind: 'point', x: x, y: y, mode: selMode }],
				tol: found.tol
			};
			surfaces.push(s);
			activeId = s.id;
			pickedIds = [];
		}
		view.classList.remove('is-busy');
		if (found.tightened) {
			els.hint.innerHTML = '<b>Tightened the selection to ' + found.tol + '.</b> At the setting you had, ' +
				'it was spreading across most of the photo, which usually means the floor or the ground ' +
				'measures about the same as the wall. Nudge the tolerance back up if it stopped too short.';
			renderList(); render(); updateUndo(); showBrushPanel();
			return;
		}
		/* Spell out the ORDER. The right-hand panel is an inspector for
		   whichever surface is selected, so setting a color before clicking
		   the next surface silently repaints the previous one. Saying
		   "click first, then color" is the whole fix. */
		els.hint.innerHTML = '<b>Selected.</b> Turn the wheel to color it. Spread too far, or missed a patch? ' +
			'Use the "Next tap on the photo" switch under the tolerance: Take away removes what you tap, Add to it adds it. ' +
			'To paint something else, choose New surface and tap that surface first, then give it a color.';
		renderList(); render(); updateUndo(); showBrushPanel();
	});

	/* ================= the box tool =================
	   A rubber band drawn as a plain div over the stage rather than onto
	   the canvas, because the canvas would have to re-run the whole
	   recolor on every pointermove to clear the last frame. The div costs
	   nothing and tracks the pointer at whatever rate the screen refreshes. */
	var rectDrag = null;

	function drawBand() {
		if (!rectDrag) { els.band.hidden = true; return; }
		var sx = view.clientWidth / W, sy = view.clientHeight / H;
		els.band.style.left = (Math.min(rectDrag.x0, rectDrag.x1) * sx + view.offsetLeft) + 'px';
		els.band.style.top = (Math.min(rectDrag.y0, rectDrag.y1) * sy + view.offsetTop) + 'px';
		els.band.style.width = (Math.abs(rectDrag.x1 - rectDrag.x0) * sx) + 'px';
		els.band.style.height = (Math.abs(rectDrag.y1 - rectDrag.y0) * sy) + 'px';
		els.band.classList.toggle('is-cut', !!rectDrag.alt);
		els.band.hidden = false;
	}

	view.addEventListener('pointerdown', function (ev) {
		if (selMode !== 'rect' || !baseData) { return; }
		ev.preventDefault();
		try { view.setPointerCapture(ev.pointerId); } catch (e) { /* not fatal */ }
		var pt = canvasPoint(ev);
		rectDrag = { x0: pt.x, y0: pt.y, x1: pt.x, y1: pt.y,
		             shift: wantAdd(ev), alt: wantCut(ev), id: ev.pointerId };
		drawBand();
	});

	view.addEventListener('pointermove', function (ev) {
		if (!rectDrag || ev.pointerId !== rectDrag.id) { return; }
		var pt = canvasPoint(ev);
		rectDrag.x1 = pt.x; rectDrag.y1 = pt.y;
		drawBand();
	});

	function cancelRect() { rectDrag = null; els.band.hidden = true; }
	view.addEventListener('pointercancel', cancelRect);

	view.addEventListener('pointerup', function (ev) {
		if (!rectDrag || ev.pointerId !== rectDrag.id) { return; }
		var d = rectDrag;
		cancelRect();
		/* a stray click rather than a box */
		if (Math.abs(d.x1 - d.x0) < 8 || Math.abs(d.y1 - d.y0) < 8) { return; }

		var a = active();
		var op = { op: d.alt ? 'cut' : 'add', kind: 'rect', x0: d.x0, y0: d.y0, x1: d.x1, y1: d.y1 };

		if (d.alt && !a) {
			els.hint.innerHTML = '<b>Nothing to cut out of yet.</b> Drag a box over the surface first, ' +
				'then hold Alt and drag to take a window or a door back out of it.';
			return;
		}

		if ((d.shift || d.alt) && a) {
			a.seeds.push(op);
			rebuildSurface(a, a.tol || parseInt(els.tol.value, 10));
			els.hint.innerHTML = d.alt
				? '<b>Cut out.</b> Alt-drag again for another opening, or shift-drag to add more of the surface.'
				: '<b>Added to the surface.</b> Alt-drag to take a window or a door back out of it.';
		} else {
			var s = {
				id: nextId++,
				type: els.surfType.value,
				hex: curHex(),
				product: els.product.value,
				mask: rectSelect(d.x0, d.y0, d.x1, d.y1),
				seeds: [op],
				tol: parseInt(els.tol.value, 10)
			};
			surfaces.push(s);
			activeId = s.id;
			pickedIds = [];
			els.hint.innerHTML = '<b>Boxed.</b> Turn the wheel to color it. Shift-drag adds another box to ' +
				'the same surface, and holding Alt while you drag cuts one back out, which is how you ' +
				'take the windows and the doors off a wall.';
		}
		renderList(); render(); updateUndo(); showBrushPanel();
	});

	els.wheel.addEventListener('pointerdown', function (e) {
		e.preventDefault();
		els.wheel.setPointerCapture(e.pointerId);
		wheelPick(e);
		var move = function (m) { wheelPick(m); };
		var up = function () {
			els.wheel.removeEventListener('pointermove', move);
			els.wheel.removeEventListener('pointerup', up);
		};
		els.wheel.addEventListener('pointermove', move);
		els.wheel.addEventListener('pointerup', up);
	});

	els.light.addEventListener('input', function () {
		cur.l = parseInt(els.light.value, 10) / 100;
		syncColor(false);
	});

	els.hex.addEventListener('input', function () {
		var rgb = parseHex(els.hex.value);
		if (!rgb) { return; }
		cur = rgbToHsl(rgb[0], rgb[1], rgb[2]);
		syncColor(false);
	});

	els.product.addEventListener('input', function () {
		var a = active();
		if (a) {
			edited().forEach(function (q) { q.product = els.product.value; });
			renderList();
		}
	});

	/* "What is this" is not a label field. Each surface type carries the
	   selection mode it needs, on the option's data-mode: brick, block and
	   cabinets want "similar" because a flood fill from one brick face stops
	   dead at the mortar, and everything else wants "connected".

	   THIS WAS DEAD FOR THREE RELEASES. The map lived in PHP, the list was
	   built with array_keys(), and the modes never reached the browser, so
	   the dropdown changed nothing but the row label. (Mike spotted it:
	   "I am not seeing changes in tolerance or texture".) Texture is a
	   separate control and has never been tied to type in any version. */
	els.surfType.addEventListener('change', function () {
		var type = els.surfType.value;
		var opt  = els.surfType.options[els.surfType.selectedIndex];
		var mode = opt ? (opt.getAttribute('data-mode') || '') : '';
		var a    = active();

		if (a) { edited().forEach(function (q) { q.type = type; }); }

		/* The type wins, Box included: this field is the plain-language way
		   to say what you are painting, so it has to be the one that decides
		   how it gets picked. Box is one click away if that is wanted. */
		if (!mode) { renderList(); return; }

		if (!a || !baseData) {
			/* Nothing selected: the type is setting up the NEXT click, so it
			   brings that mode's starting tolerance with it. */
			setModeFromUser(mode);
			renderList();
			return;
		}

		/* A surface IS selected, so this re-cuts it. CHANGE ONE VARIABLE:
		   the mode moves, the tolerance does NOT. setModeFromUser would pull
		   the slider to the new mode's default, and re-cutting at a different
		   mode AND a different tolerance is why switching the type back did
		   not put the old selection back. Measured: connected perimeter 5380,
		   Brick 6316, back to stucco 3242 instead of 5380. Keeping each
		   surface's own tolerance makes the round trip exact.

		   Picking Brick after a connected click that caught one brick should
		   FIX that click, not just rename it. Only the seeds' mode is
		   rewritten, so the painter's actual clicks are never lost. Rect
		   seeds are left alone: a dragged box ignores mode and the painter
		   meant that box. */
		setMode(mode);

		var group = edited();
		var recut = false;
		group.forEach(function (q) {
			(q.seeds || []).forEach(function (sd) {
				if (sd.kind !== 'rect' && sd.mode !== mode) { sd.mode = mode; recut = true; }
			});
		});
		if (recut) {
			view.classList.add('is-busy');
			group.forEach(function (q) {
				rebuildSurface(q, q.tol || parseInt(els.tol.value, 10));
			});
			render();
			view.classList.remove('is-busy');
			/* keep the slider honest about the surface it is now pointing at */
			var act = active();
			if (act && act.tol) { showTol(act.tol); }
		}
		renderList();
	});

	els.tol.addEventListener('input', function () {
		tolTouched = true;
		els.tolVal.textContent = els.tol.value;
		/* With a surface selected the slider is not a setting for the NEXT
		   click, it re-cuts the one already on screen. */
		if (active()) { scheduleRebuild(parseInt(els.tol.value, 10)); }
	});
	els.tex.addEventListener('input', function () {
		els.texVal.textContent = els.tex.value + '%';
		render();
	});

	// ---- getting a photo in ------------------------------------------------
	// Three ways in, one handler out. The toolbar button and the empty stage
	// both open the library; the camera button opens the camera through a
	// SEPARATE input carrying capture="environment" (see the markup for why it
	// cannot be the same one); a dragged file skips the picker entirely.
	function takeFile(f) {
		if (!f || !/^image\//.test(f.type || '')) { return; }
		lastFile = f;
		var rd = new FileReader();
		rd.onload = function () { setImage(rd.result, f.name); };
		rd.readAsDataURL(f);
	}
	function onPicked(e) { takeFile(e.target.files && e.target.files[0]); }

	$('poVisLoad').addEventListener('click', function () { $('poVisFile').click(); });
	$('poVisFile').addEventListener('change', onPicked);
	// Job-photo strip (2026-10-01): one tap loads a photo already on the
	// job, same path a chosen file takes. The image is same-origin (the
	// private-file view or the media library), so the canvas stays
	// readable for the flood fill.
	var thumbStrip = $('poVisThumbs');
	if (thumbStrip) {
		thumbStrip.addEventListener('click', function (ev) {
			var b = ev.target.closest('.po-aiv-thumb');
			if (!b) { return; }
			Array.prototype.forEach.call(thumbStrip.querySelectorAll('.po-aiv-thumb'), function (x) { x.classList.remove('is-on'); });
			b.classList.add('is-on');
			lastFile = null;
			setImage(b.getAttribute('data-url'), b.getAttribute('data-caption') || 'Job photo');
		});
	}
	var camInput = $('poVisCamera');
	if (camInput) { camInput.addEventListener('change', onPicked); }

	var drop = $('poVisDrop');
	if (drop) {
		// Anywhere in the empty area opens the library. The two buttons inside
		// stop the event so a deliberate tap on one is not also treated as a
		// tap on the zone behind it.
		drop.addEventListener('click', function () { $('poVisFile').click(); });
		var pick = $('poVisDropPick');
		if (pick) { pick.addEventListener('click', function (ev) { ev.stopPropagation(); $('poVisFile').click(); }); }
		var cam = $('poVisDropCam');
		if (cam && camInput) { cam.addEventListener('click', function (ev) { ev.stopPropagation(); camInput.click(); }); }

		// Drag and drop, desktop only in practice. dragover must be cancelled
		// or the browser navigates away to the dropped file instead.
		['dragenter', 'dragover'].forEach(function (t) {
			drop.addEventListener(t, function (ev) { ev.preventDefault(); drop.classList.add('is-over'); });
		});
		['dragleave', 'dragend'].forEach(function (t) {
			drop.addEventListener(t, function () { drop.classList.remove('is-over'); });
		});
		drop.addEventListener('drop', function (ev) {
			ev.preventDefault();
			drop.classList.remove('is-over');
			takeFile(ev.dataTransfer && ev.dataTransfer.files && ev.dataTransfer.files[0]);
		});
	}

	var MODE_NOTE = {
		connected: 'One continuous surface, stopping at any edge. Right for stucco, siding and a wall plane.',
		similar:   'Every matching area in the photo, connected or not. Right for brick and block faces, or a wall that furniture has broken up.',
		rect:      'Drag a box over the surface. Shift-drag adds another box, and holding Alt while you drag cuts one back out, for windows and doors.'
	};
	var MODE_BTN = { connected: 'poVisModeConnected', similar: 'poVisModeSimilar', rect: 'poVisModeRect' };

	function setMode(m) {
		selMode = m;
		var k;
		for (k in MODE_BTN) {
			if (!Object.prototype.hasOwnProperty.call(MODE_BTN, k)) { continue; }
			var b = $(MODE_BTN[k]);
			b.classList.toggle('is-on', k === m);
			b.setAttribute('aria-checked', String(k === m));
		}
		/* A box has no tolerance to speak of, so the slider says so rather
		   than sitting there looking live and doing nothing. */
		var boxed = m === 'rect';
		els.tol.disabled = boxed;
		els.tolRow.classList.toggle('is-off', boxed);
		view.classList.toggle('is-boxing', boxed);
		/* poVisModeNote is the TEXT INSIDE the (i) tooltip beside the label,
		   not a line on the page. The live-recut sentence is only true where
		   a tolerance applies, so both get rewritten together. */
		$('poVisModeNote').textContent = MODE_NOTE[m] +
			(boxed ? '' : ' With a surface selected, dragging the tolerance re-cuts it straight away.');
	}

	/* Picking a mode by hand moves the slider to that mode's starting
	   point, the same number the Find button would have used. */
	function setModeFromUser(m) {
		setMode(m);
		if (!tolTouched && MODE_TOL[m]) { showTol(MODE_TOL[m]); }
	}
	$('poVisModeConnected').addEventListener('click', function () { setModeFromUser('connected'); });
	$('poVisModeSimilar').addEventListener('click', function () { setModeFromUser('similar'); });
	$('poVisModeRect').addEventListener('click', function () { setModeFromUser('rect'); });

	var cmp = $('poVisCompare');
	function showOrig() { if (!baseData) { return; } showingOriginal = true; render(); }
	function showNew() { if (!baseData) { return; } showingOriginal = false; render(); }
	cmp.addEventListener('pointerdown', showOrig);
	cmp.addEventListener('pointerup', showNew);
	cmp.addEventListener('pointerleave', showNew);
	cmp.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { showOrig(); } });
	cmp.addEventListener('keyup', showNew);

	els.btnUndo.addEventListener('click', function () {
		/* One step back, not one surface back (2026-10-01). A surface built
		   from several taps (add, take away) loses its LAST tap and is
		   rebuilt; a surface with one tap is removed, as before. */
		var a = active();
		if (a && a.seeds && a.seeds.length > 1) {
			a.seeds.pop();
			rebuildSurface(a, a.tol || parseInt(els.tol.value, 10));
			els.hint.innerHTML = '<b>Undid the last tap.</b> The surface is back to how it was before it.';
			renderList(); render(); updateUndo(); showBrushPanel();
			return;
		}
		surfaces.pop();
		pickedIds = [];
		activeId = surfaces.length ? surfaces[surfaces.length - 1].id : null;
		renderList(); render(); updateUndo(); showBrushPanel();
	});

	$('poVisPrint').addEventListener('click', function () { window.print(); });

	/* The selection outline is drawn INTO the canvas, so CSS cannot hide it
	   the way it hides the controls. Without this the customer's printout
	   carries a dashed pink line around the wall, which is the one thing on
	   the page that is for the painter and not for them. Repainting on
	   beforeprint is synchronous, so the clean frame is what gets captured. */
	/* po-vis-printing is what lets the print stylesheet strip the sidebar,
	   the top bar and the page heading. It goes on for a print STARTED FROM
	   THIS SCREEN and comes straight back off, so no other page's printout
	   is touched. beforeprint fires for Ctrl+P too, not just our button. */
	window.addEventListener('beforeprint', function () {
		document.body.classList.add('po-vis-printing');
		hideOutline = true;
		render();
	});
	window.addEventListener('afterprint', function () {
		document.body.classList.remove('po-vis-printing');
		hideOutline = false;
		render();
	});

	/* The caveat the customer needs is in the page markup, which the print
	   sheet carries but a downloaded PNG does not: that file gets texted or
	   emailed on its own with no page around it. So the export composites
	   the note onto the image. It also hides the selection outline for the
	   same reason beforeprint does above, which that handler never covered:
	   the painter's dashed pink line is not for the customer. */
	var PNG_NOTE = 'Screen approximation, not a color match. ' +
		'Confirm with a physical sample or a test patch before ordering paint.';

	function exportCanvas() {
		var pad  = Math.max(10, Math.round(view.width * 0.018));
		var fs   = Math.max(11, Math.round(view.width * 0.019));
		var lh   = Math.round(fs * 1.35);
		var font = fs + 'px system-ui, -apple-system, \'Segoe UI\', Roboto, sans-serif';

		/* measure on a scratch context: setting width or height on the real
		   one resets its state, font included, and the strip height is not
		   known until the wrap is. */
		var meas = document.createElement('canvas').getContext('2d');
		meas.font = font;
		var maxw  = view.width - pad * 2;
		var words = PNG_NOTE.split(' ');
		var lines = [];
		var line  = '';
		for (var i = 0; i < words.length; i++) {
			var test = line ? line + ' ' + words[i] : words[i];
			if (line && meas.measureText(test).width > maxw) { lines.push(line); line = words[i]; }
			else { line = test; }
		}
		if (line) { lines.push(line); }

		var out = document.createElement('canvas');
		out.width  = view.width;
		out.height = view.height + pad * 2 + lines.length * lh;

		var octx = out.getContext('2d');
		octx.fillStyle = '#ffffff';
		octx.fillRect(0, 0, out.width, out.height);
		octx.drawImage(view, 0, 0);
		octx.fillStyle = '#5b646d';
		octx.font = font;
		octx.textBaseline = 'top';
		for (var j = 0; j < lines.length; j++) {
			octx.fillText(lines[j], pad, view.height + pad + j * lh);
		}
		return out;
	}

	els.btnPng.addEventListener('click', function () {
		if (!baseData) { return; }
		var wasHidden = hideOutline;
		hideOutline = true;
		render();
		var out = exportCanvas();
		hideOutline = wasHidden;
		render();
		out.toBlob(function (blob) {
			if (!blob) { return; }
			var a = active();
			var name = 'paintclarity-' +
				(a ? a.type.toLowerCase().replace(/[^a-z]+/g, '-') : 'render') + '.png';
			var url = URL.createObjectURL(blob);
			var link = document.createElement('a');
			link.href = url;
			link.download = name;
			document.body.appendChild(link);
			link.click();
			document.body.removeChild(link);
			/* give the browser a beat to start the save before revoking */
			setTimeout(function () { URL.revokeObjectURL(url); }, 20000);
		}, 'image/png');
	});

	/* The field is a screen control and the sheet line is what prints, so
	   one has to follow the other. An empty value hides the whole line
	   rather than printing a label with nothing after it. */
	function syncSheetFor() {
		if (!els.forInput || !els.sheetFor || !els.sheetForWrap) { return; }
		var v = els.forInput.value.replace(/\s+/g, ' ').trim();
		els.sheetFor.textContent = v;
		els.sheetForWrap.hidden = v === '';
	}
	if (els.forInput) {
		els.forInput.addEventListener('input', syncSheetFor);
		syncSheetFor();
	}

	/* The wheel disclosure. Its open state is remembered, because a painter
	   who wants the wheel out wants it out every time; wrapped in try/catch
	   since storage throws in a private window and a thrown error here would
	   take the whole tool down for a preference. */
	var WHEEL_KEY = 'paintops_vis_wheel_open';

	function setWheelOpen(open, remember) {
		if (!els.wheelToggle || !els.wheelBox) { return; }
		els.wheelBox.hidden = !open;
		els.wheelToggle.setAttribute('aria-expanded', String(open));
		/* placeDot measures the wheel's RENDERED width. While the box is
		   hidden that is 0, so the dot has to be placed after it is shown or
		   it lands in the corner. */
		if (open) { placeDot(); }
		if (!remember) { return; }
		try { window.localStorage.setItem(WHEEL_KEY, open ? '1' : '0'); } catch (e) {}
	}

	if (els.wheelToggle) {
		els.wheelToggle.addEventListener('click', function () {
			setWheelOpen(els.wheelBox.hidden, true);
		});
		var saved = null;
		try { saved = window.localStorage.getItem(WHEEL_KEY); } catch (e) {}
		if (saved === '1') { setWheelOpen(true, false); }
	}

	/* ================= boot ================= */
	els.tolVal.textContent = els.tol.value;
	els.texVal.textContent = els.tex.value + '%';
	drawWheel();
	syncColor(false);
	updateUndo();
	window.addEventListener('resize', placeDot);
}());
