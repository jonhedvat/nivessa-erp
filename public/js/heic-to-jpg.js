/*
 * iPhone HEIC/HEIF photos -> JPG, in the browser, the moment a file is picked.
 *
 * Chrome/Edge/Firefox can't display .heic, so an uploaded HEIC product image
 * showed broken everywhere except Safari. This runs on every file input in the
 * ERP: it catches the change event in the capture phase (before
 * bootstrap-fileinput / page handlers see it), converts any HEIC files to JPG,
 * swaps them into the input, then fires change again with the JPGs.
 * heic2any (~1MB) is only downloaded the first time someone picks a HEIC.
 */
(function () {
    var HEIC2ANY_SRC = 'https://cdn.jsdelivr.net/npm/heic2any@0.0.4/dist/heic2any.min.js';
    var loading = null;

    function isHeic(f) {
        var t = (f.type || '').toLowerCase();
        return t === 'image/heic' || t === 'image/heif' || /\.(heic|heif)$/i.test(f.name || '');
    }

    function loadLib() {
        if (window.heic2any) return Promise.resolve(window.heic2any);
        if (loading) return loading;
        loading = new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = HEIC2ANY_SRC;
            s.onload = function () { resolve(window.heic2any); };
            s.onerror = function () { loading = null; reject(new Error('Could not load HEIC converter')); };
            document.head.appendChild(s);
        });
        return loading;
    }

    function toJpg(file) {
        return loadLib().then(function (heic2any) {
            return heic2any({ blob: file, toType: 'image/jpeg', quality: 0.9 });
        }).then(function (out) {
            return shrink(Array.isArray(out) ? out[0] : out);
        }).then(function (blob) {
            var name = (file.name || 'photo').replace(/\.(heic|heif)$/i, '') + '.jpg';
            return new File([blob], name, { type: 'image/jpeg', lastModified: Date.now() });
        });
    }

    // Full-size iPhone photos can top the ERP's 5MB upload limit (and get
    // silently dropped), so cap the long side at 2400px.
    var MAX_SIDE = 2400;
    function shrink(blob) {
        return new Promise(function (resolve) {
            var url = URL.createObjectURL(blob);
            var img = new Image();
            img.onload = function () {
                var w = img.naturalWidth, h = img.naturalHeight, k = Math.min(1, MAX_SIDE / Math.max(w, h));
                if (k >= 1) { URL.revokeObjectURL(url); return resolve(blob); }
                var c = document.createElement('canvas');
                c.width = Math.round(w * k); c.height = Math.round(h * k);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                URL.revokeObjectURL(url);
                c.toBlob(function (b) { resolve(b || blob); }, 'image/jpeg', 0.88);
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve(blob); };
            img.src = url;
        });
    }

    function notify(kind, msg) {
        if (window.toastr && toastr[kind]) toastr[kind](msg);
    }

    document.addEventListener('change', function (e) {
        var input = e.target;
        if (!input || input.tagName !== 'INPUT' || input.type !== 'file' || !input.files) return;
        var files = Array.prototype.slice.call(input.files);
        if (!files.some(isHeic) || typeof DataTransfer === 'undefined') return;

        // Hold the event until the JPGs are ready.
        e.stopImmediatePropagation();
        e.preventDefault();
        notify('info', 'Converting iPhone photo to JPG…');

        Promise.all(files.map(function (f) { return isHeic(f) ? toJpg(f) : f; }))
            .then(function (converted) {
                var dt = new DataTransfer();
                converted.forEach(function (f) { dt.items.add(f); });
                input.files = dt.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            })
            .catch(function () {
                input.value = '';
                notify('error', 'Could not convert that HEIC photo. Save it as JPG and try again.');
            });
    }, true);
})();
