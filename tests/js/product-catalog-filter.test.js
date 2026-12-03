const { test } = require('node:test');
const assert = require('node:assert/strict');
const { buildFormUrl, createLoader, controlledLink, syncHeadMetadata } = require('../../assets/js/product-catalog-filter');

test('GET forms keep canonical controls, omit empty values and reset pagination', () => {
    const savedLocation = global.location;
    global.location = new URL('https://example.test/products.html');
    try {
        const url = new URL(buildFormUrl('/products.html?page=9&utm_source=old', [
            ['keyword', 'bolt'], ['brand', '2,4'], ['pmin', ''], ['sort', 'newest'], ['page', '9'],
        ]));
        assert.equal(url.pathname, '/products.html');
        assert.deepEqual(Object.fromEntries(url.searchParams), {
            keyword: 'bolt', brand: '2,4', sort: 'newest',
        });
    } finally {
        if (savedLocation === undefined) delete global.location;
        else global.location = savedLocation;
    }
});

test('loader sends a same-origin GET contract and only returns the newest response', async () => {
    const pending = [];
    const calls = [];
    const loader = createLoader((url, options) => {
        calls.push([url, options]);
        return new Promise(resolve => pending.push(resolve));
    });
    const first = loader.load('/products.html?keyword=old');
    const second = loader.load('/products.html?keyword=new');

    assert.equal(calls[0][1].method, 'GET');
    assert.equal(calls[0][1].credentials, 'same-origin');
    assert.equal(calls[0][1].headers['X-Requested-With'], 'XMLHttpRequest');
    assert.equal(calls[0][1].signal.aborted, true);
    assert.equal(calls[1][1].signal.aborted, false);

    pending[1]({ ok: true, url: 'https://example.test/products.html?keyword=new', text: async () => '<main>new</main>' });
    assert.deepEqual(await second, {
        html: '<main>new</main>', url: 'https://example.test/products.html?keyword=new',
    });
    pending[0]({ ok: true, url: 'https://example.test/products.html?keyword=old', text: async () => '<main>old</main>' });
    assert.equal(await first, null);
});

test('loader rejects non-success HTTP responses', async () => {
    const loader = createLoader(async () => ({ ok: false, text: async () => '' }));
    await assert.rejects(loader.load('/products.html'), /catalog-http/);
});

test('only links inside catalog controls are intercepted', () => {
    const root = { contains: () => true };
    const filter = {
        target: '', hasAttribute: () => false,
        closest: selector => selector.includes('data-catalog-facets') ? {} : null,
    };
    const pagination = {
        target: '', hasAttribute: () => false,
        closest: selector => selector.includes('data-catalog-pagination') ? {} : null,
    };
    const category = {
        target: '', hasAttribute: () => false,
        closest: selector => selector.includes('data-catalog-categories') ? {} : null,
    };
    const product = { target: '', hasAttribute: () => false, closest: () => null };
    assert.equal(controlledLink(filter, root), true);
    assert.equal(controlledLink(pagination, root), true);
    assert.equal(controlledLink(category, root), false);
    assert.equal(controlledLink(product, root), false);
});

test('AJAX navigation synchronizes canonical URL and document title from the fetched page', () => {
    const canonical = {
        href: 'https://example.test/products.html',
        getAttribute(name) { return name === 'href' ? this.href : null; },
        setAttribute(name, value) { if (name === 'href') this.href = value; },
    };
    const nextCanonical = {
        getAttribute: name => name === 'href'
            ? 'https://example.test/en/products/page/2.html?keyword=bolt%20nut'
            : null,
    };
    const doc = {
        title: 'Products - Example',
        querySelector: selector => selector === 'link[rel="canonical"]' ? canonical : null,
    };
    const parsed = {
        title: 'Filtered products - Example',
        querySelector: selector => selector === 'link[rel="canonical"]' ? nextCanonical : null,
    };

    syncHeadMetadata(doc, parsed);

    assert.equal(canonical.href, 'https://example.test/en/products/page/2.html?keyword=bolt%20nut');
    assert.equal(doc.title, 'Filtered products - Example');
});

test('AJAX metadata sync does not erase the current canonical URL or title when response metadata is absent', () => {
    const canonical = {
        href: 'https://example.test/products.html?keyword=bolt',
        getAttribute(name) { return name === 'href' ? this.href : null; },
        setAttribute(name, value) { if (name === 'href') this.href = value; },
    };
    const doc = {
        title: 'Products - Example',
        querySelector: selector => selector === 'link[rel="canonical"]' ? canonical : null,
    };
    const parsed = { title: '', querySelector: () => null };

    syncHeadMetadata(doc, parsed);

    assert.equal(canonical.href, 'https://example.test/products.html?keyword=bolt');
    assert.equal(doc.title, 'Products - Example');
});

test('boot quietly leaves native GET navigation in place when fetch is unavailable', () => {
    const savedFetch = global.fetch;
    delete global.fetch;
    try {
        const doc = { querySelector: () => ({}) };
        const { boot } = require('../../assets/js/product-catalog-filter');
        assert.equal(boot(doc), null);
    } finally {
        global.fetch = savedFetch;
    }
});

test('2.3.4 spec range fields collapse to spec_x=min~max, spec keys sort by code before sort, ~ and , stay readable', () => {
    const savedLocation = global.location;
    global.location = new URL('https://example.test/product.html');
    try {
        const href = buildFormUrl('/product.html', [
            ['keyword', 'pump'], ['spec_temp', '-20~'], ['spec_material', 'ss304,steel'], ['sort', 'newest'],
            ['spec_length[min]', ' 10 '], ['spec_length[max]', '50'], ['spec_weight[min]', ''], ['spec_weight[max]', ''], ['page', '3'],
        ]);
        assert.equal(href, 'https://example.test/product.html?keyword=pump&spec_length=10~50&spec_material=ss304,steel&spec_temp=-20~&sort=newest');
        assert.equal(buildFormUrl('/product.html', [['spec_length[max]', '30']]), 'https://example.test/product.html?spec_length=~30');
        assert.equal(buildFormUrl('/product.html', [['spec_length[min]', ''], ['spec_length[max]', '']]), 'https://example.test/product.html');
    } finally {
        if (savedLocation === undefined) delete global.location;
        else global.location = savedLocation;
    }
});

test('2.3.4 AJAX metadata sync adds, updates and removes the robots meta of spec-filtered pages', () => {
    const element = (attrs) => ({
        attrs: { ...attrs }, removed: false,
        getAttribute(name) { return this.attrs[name] ?? null; },
        setAttribute(name, value) { this.attrs[name] = String(value); },
        remove() { this.removed = true; current.robots = null; },
    });
    const current = { canonical: element({ href: '/product.html?spec_x=1' }), robots: null };
    const doc = {
        title: 'Old',
        head: { appendChild(node) { current.robots = node; } },
        importNode(node) { return element(node.attrs); },
        querySelector(selector) { return selector.startsWith('link') ? current.canonical : current.robots; },
    };
    const parsed = (robots) => ({
        title: 'New',
        querySelector(selector) { return selector.startsWith('link') ? element({ href: '/product.html' }) : (robots ? element({ name: 'robots', content: robots }) : null); },
    });
    syncHeadMetadata(doc, parsed('noindex,follow'));
    assert.equal(current.robots.getAttribute('content'), 'noindex,follow');
    assert.equal(current.canonical.getAttribute('href'), '/product.html');
    syncHeadMetadata(doc, parsed('noindex'));
    assert.equal(current.robots.getAttribute('content'), 'noindex');
    syncHeadMetadata(doc, parsed(null));
    assert.equal(current.robots, null);
});

test('2.3.4 AJAX navigation refreshes the header language links so filters follow a language switch', () => {
    const { syncLanguageLinks } = require('../../assets/js/product-catalog-filter');
    const link = (lang, href) => ({ attrs: { hreflang: lang, href }, getAttribute(n) { return this.attrs[n] ?? null; }, setAttribute(n, v) { this.attrs[n] = v; } });
    const current = [link('en', '/en/product-en.html'), link('ja', '/ja/product-ja.html'), link('en', '/en/product-en.html')];
    const fetched = [link('en', '/en/product-en.html?spec_material=ss304'), link('ja', '/ja/product-ja.html?spec_material=ss304')];
    syncLanguageLinks({ querySelectorAll: () => current }, { querySelectorAll: () => fetched });
    assert.deepEqual(current.map(a => a.getAttribute('href')), ['/en/product-en.html?spec_material=ss304', '/ja/product-ja.html?spec_material=ss304', '/en/product-en.html?spec_material=ss304']);
});
