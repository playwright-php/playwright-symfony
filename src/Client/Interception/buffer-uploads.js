function bufferUploads(baseURL) {
    // The fetch wrapper runs in a context init script. Page and context scripts can run in either order.
    const enabled = Symbol.for('playwright-php.bufferUploads');
    if (location.origin !== new URL(baseURL).origin || window[enabled]) return;
    window[enabled] = true;

    const prototype = XMLHttpRequest.prototype;
    const {open, send, abort, setRequestHeader} = prototype;
    const requests = new WeakMap();

    prototype.open = function (method, url, async = true) {
        requests.delete(this);
        open.apply(this, arguments);
        if (async && !/^(GET|HEAD)$/i.test(method) && new URL(url, document.baseURI).origin === location.origin) {
            requests.set(this, {});
        }
    };

    prototype.setRequestHeader = function (name, value) {
        if (requests.get(this)?.pending) throw new DOMException('Request already sent', 'InvalidStateError');
        setRequestHeader.call(this, name, value);
        // Never append a second boundary to a content type supplied by the application.
        if (String(name).toLowerCase() === 'content-type') requests.delete(this);
    };

    prototype.abort = function () {
        const pending = requests.get(this)?.pending;
        requests.delete(this);
        abort.call(this);
        if (pending) {
            this.dispatchEvent(new ProgressEvent('abort'));
            this.dispatchEvent(new ProgressEvent('loadend'));
        }
    };

    prototype.send = function (body) {
        const request = requests.get(this);
        if (request?.pending) throw new DOMException('Request already sent', 'InvalidStateError');
        if (!request || !(body instanceof FormData) || !hasFile(body)) {
            requests.delete(this);
            return send.apply(this, arguments);
        }

        // Let the browser encode FormData. Playwright can omit file parts from intercepted bodies.
        const encoded = new Response(body);
        request.pending = true;
        encoded.arrayBuffer().then(bytes => {
            // abort() or a later open() can invalidate this send while the file is being read.
            if (requests.get(this) !== request) return;
            setRequestHeader.call(this, 'Content-Type', encoded.headers.get('Content-Type'));
            request.pending = false;
            send.call(this, bytes);
            if (requests.get(this) === request) requests.delete(this);
        }).catch(() => {
            if (requests.get(this) !== request) return;
            requests.delete(this);
            abort.call(this);
            this.dispatchEvent(new ProgressEvent('error'));
            this.dispatchEvent(new ProgressEvent('loadend'));
        });
    };

    function hasFile(form) {
        for (const value of form.values()) {
            if (value instanceof Blob) return true;
        }
        return false;
    }
}
