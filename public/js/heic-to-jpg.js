/*
 * Photo prep for every file input in the ERP, the moment a file is picked:
 *
 * 1. iPhone HEIC/HEIF -> JPG. Chrome/Edge/Firefox can't display .heic, so an
 *    uploaded HEIC product image showed broken everywhere except Safari.
 *    heic2any (~1MB) is only downloaded the first time someone picks a HEIC.
 * 2. Big photos are shrunk to a small JPG. The ERP's web server (nginx)
 *    rejects any request over ~1MB with "HTTP 413", so a single phone photo
 *    made Save Product fail. Each photo is brought under ~300KB so a save
 *    with a main image + extra photos still fits.
 *
 * It catches the change event in the capture phase (before
 * bootstrap-fileinput / page handlers see it), swaps the prepared files into
 * the input, then fires change again with them.
 */
(function () {
    // heic-to tracks current libheif (decodes newer iPhone HEICs that the
    // 2023 heic2any can't); heic2any stays as a last resort.
    var HEICTO_SRC = 'https://cdn.jsdelivr.net/npm/heic-to@1.6.7/dist/iife/heic-to.js';
    var HEIC2ANY_SRC = 'https://cdn.jsdelivr.net/npm/heic2any@0.0.4/dist/heic2any.min.js';
    var SHRINK_OVER = 300 * 1024;      // leave small images (logos etc.) untouched
    var STEPS = [[1600, 0.82], [1200, 0.75], [900, 0.7]]; // [max side px, jpeg quality]
    var loaded = {};

    function isHeic(f) {
        var t = (f.type || '').toLowerCase();
        return t === 'image/heic' || t === 'image/heif' || /\.(heic|heif)$/i.test(f.name || '');
    }

    function isShrinkable(f) {
        return /^image\/(jpeg|png|webp)$/i.test(f.type || '') && f.size > SHRINK_OVER;
    }

    function loadScript(src, globalName) {
        if (window[globalName]) return Promise.resolve(window[globalName]);
        if (loaded[src]) return loaded[src];
        loaded[src] = new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = src;
            s.onload = function () {
                window[globalName] ? resolve(window[globalName]) : reject(new Error(globalName + ' missing'));
            };
            s.onerror = function () { delete loaded[src]; reject(new Error('could not load ' + globalName)); };
            document.head.appendChild(s);
        });
        return loaded[src];
    }

    function loadImage(blob) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(blob);
            var img = new Image();
            img.onload = function () { URL.revokeObjectURL(url); resolve(img); };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('bad image')); };
            img.src = url;
        });
    }

    function encode(img, maxSide, quality) {
        var w = img.naturalWidth, h = img.naturalHeight, k = Math.min(1, maxSide / Math.max(w, h));
        var c = document.createElement('canvas');
        c.width = Math.max(1, Math.round(w * k)); c.height = Math.max(1, Math.round(h * k));
        var ctx = c.getContext('2d');
        ctx.fillStyle = '#fff'; // PNG transparency -> white, not black
        ctx.fillRect(0, 0, c.width, c.height);
        ctx.drawImage(img, 0, 0, c.width, c.height);
        return new Promise(function (resolve) { c.toBlob(resolve, 'image/jpeg', quality); });
    }

    // Re-encode as JPG, stepping down until it's under SHRINK_OVER (or we run
    // out of steps). force=true always returns a JPG (used for HEIC input, so
    // a compact HEIC never slips through as-is); otherwise the smaller of
    // original vs re-encoded wins. Rejects if the browser can't read the image.
    function shrink(blob, force) {
        return loadImage(blob).then(function (img) {
            var i = 0, best = force ? null : blob;
            function next() {
                if (i >= STEPS.length) return best;
                var step = STEPS[i++];
                return encode(img, step[0], step[1]).then(function (b) {
                    if (b && (!best || b.size < best.size)) best = b;
                    if (!best) throw new Error('encode failed');
                    return best.size <= SHRINK_OVER ? best : next();
                });
            }
            return next();
        });
    }

    function asJpg(out) {
        var jpg = Array.isArray(out) ? out[0] : out;
        return shrink(jpg, true).catch(function () { return jpg; });
    }

    function heicViaLib(file) {
        return loadScript(HEICTO_SRC, 'HeicTo').then(function (HeicTo) {
            return HeicTo({ blob: file, type: 'image/jpeg', quality: 0.9 });
        }).then(asJpg).catch(function (e1) {
            return loadScript(HEIC2ANY_SRC, 'heic2any').then(function (heic2any) {
                return heic2any({ blob: file, toType: 'image/jpeg', quality: 0.9 });
            }).then(asJpg).catch(function (e2) {
                throw new Error((e1 && e1.message || e1) + ' / ' + (e2 && e2.message || e2));
            });
        });
    }

    function prepare(file) {
        var start = isHeic(file)
            // Let the browser read it first: covers ".HEIC" files that are
            // really JPGs (AirDrop/exports; heic2any errors on those) and real
            // HEIC in Safari. Only fall back to heic2any if that fails.
            ? shrink(file, true).catch(function () { return heicViaLib(file); })
            : shrink(file, false).catch(function () { return file; });
        return start.then(function (blob) {
            if (blob === file) return file;
            var name = (file.name || 'photo').replace(/\.[A-Za-z0-9]+$/, '') + '.jpg';
            return new File([blob], name, { type: blob.type || 'image/jpeg', lastModified: Date.now() });
        });
    }

    function notify(kind, msg) {
        if (window.toastr && toastr[kind]) toastr[kind](msg);
    }

    document.addEventListener('change', function (e) {
        var input = e.target;
        if (!input || input.tagName !== 'INPUT' || input.type !== 'file' || !input.files) return;
        if (input.hasAttribute('data-no-photo-prep')) return;
        var files = Array.prototype.slice.call(input.files);
        var todo = files.some(function (f) { return isHeic(f) || isShrinkable(f); });
        if (!todo || typeof DataTransfer === 'undefined') return;

        // Hold the event until the prepared files are ready.
        e.stopImmediatePropagation();
        e.preventDefault();
        if (files.some(isHeic)) notify('info', 'Converting iPhone photo to JPG…');

        Promise.all(files.map(function (f) { return (isHeic(f) || isShrinkable(f)) ? prepare(f) : f; }))
            .then(function (prepared) {
                var dt = new DataTransfer();
                prepared.forEach(function (f) { dt.items.add(f); });
                input.files = dt.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            })
            .catch(function (err) {
                input.value = '';
                var why = String((err && (err.message || err.code)) || err || '').slice(0, 120);
                notify('error', 'This photo could not be converted' + (why ? ' (' + why + ')' : '') + '. On the iPhone, set Settings > Camera > Formats > Most Compatible (or screenshot the photo) and try again.');
                if (window.console) console.warn('photo prep failed', err);
            });
    }, true);
})();
