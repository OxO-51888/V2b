const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const root = process.env.CLIENT_IMPORT_PUBLIC || path.resolve(__dirname, '../../public');
const nini = fs.readFileSync(path.join(root, 'theme/NINI/assets/v1/core.js'), 'utf8');
const legacy = fs.readFileSync(path.join(root, 'theme/default/assets/umi.js'), 'utf8');

function renderers(url, name) {
    const N = {state: {sub: {subscribe_url: url}}, actions: {}};
    const context = {N, S: N.state, settings: {title: name}, encodeURIComponent,
        clientSubscriptionURL: () => /^https?:\/\//i.test(url) ? url : ''};
    const start = nini.indexOf('  N.subscriptionURL=');
    const end = nini.indexOf("  N.actions['subscription-qr']", start);
    assert.ok(start > 0 && end > start);
    vm.runInNewContext(nini.match(/  N\.clipboardName = [^\n]+/)[0] + '\n' + nini.slice(start, end), context);
    const methods = legacy.slice(legacy.indexOf('            subscriptionURL(mode) {'), legacy.indexOf('            clientURL(client) {'));
    const old = vm.runInNewContext('new (class {' + methods + '})()', {window: {settings: {title: name}}, encodeURIComponent});
    old.props = {subscribeUrl: url};
    return {modern: N.subscriptionURL('qr'), old: old.subscriptionURL('qr'),
        modernCopy: N.subscriptionURL('copy'), oldCopy: old.subscriptionURL('copy'), N, context};
}

test('both complete production bundles parse', () => {
    new vm.Script(nini);
    new vm.Script(legacy);
});

const names = ['\u4e00\u5143\u673a\u573a.ws', '\u6309\u91cf\u7ad9', 'OvO',
    '\u4e00\u5143\u673a\u573a.biz', 'Clash', '\u4fbf\u5b9c\u673a\u573a', 'A & B # 100% "<>"', '',
    '\u4e00\u5143\u673a\u573a', '\u4e00\u5143\u673a\u573a\u6309\u91cf\u7ad9'];
const urls = [
    'https://subscription.example.test/api/v1/client/subscribe?token=fixture%2B%2F%3D&flag=shadowrocket',
    'https://192.0.2.1:5186/api/v1/client/subscribe?token=fixture',
    'https://192.0.2.1/proxy?url=https%3A%2F%2Fsubscription.example.test%2Fsub%3Ftoken%3Dfixture%2526safe%26flag%3Dshadowrocket',
    'https://192.0.2.1/proxy?url=https://subscription.example.test/sub?token=fixture',
    'https://subscription.example.test/sub?token=fixture#old-name',
    'https://[2001:db8::1]:5186/sub?token=fixture',
];
for (const name of names) {
    for (const url of urls) {
        test(`same name and unchanged request in both themes: ${name || 'fallback'} / ${urls.indexOf(url)}`, () => {
            const result = renderers(url, name);
            assert.equal(result.modern, result.old);
            const prefix = url.split('#')[0] + '#';
            const title = name || '\u8ba2\u9605';
            assert.equal(result.modern, prefix + encodeURIComponent(title));
            assert.equal(result.modernCopy, result.oldCopy);
            assert.equal(result.modernCopy, prefix + (name.startsWith('A &') ? encodeURIComponent(title) : title));
            assert.equal(new URL(result.modernCopy).href, new URL(result.modern).href);
            assert.equal(result.modern.split('#')[0], url.split('#')[0]);
            assert.equal(decodeURIComponent(new URL(result.modern).hash.slice(1)), name || '\u8ba2\u9605');
            const before = new URL(url), after = new URL(result.modern);
            assert.equal(after.origin, before.origin);
            assert.equal(after.pathname + after.search, before.pathname + before.search);
            assert.equal(after.searchParams.get('url'), before.searchParams.get('url'));
            assert.equal(result.N.state.sub.subscribe_url, url);
        });
    }
}

test('only the clipboard gets a readable Chinese name; reserved characters remain escaped', () => {
    const result = renderers(urls[4], '  A#\u4e00\u5143 & 100%?  ');
    const expected = urls[4].split('#')[0] + '#A%23\u4e00\u5143%20%26%20100%25%3F';
    assert.equal(result.modernCopy, expected);
    assert.equal(result.oldCopy, expected);
    assert.equal(result.modern, new URL(expected).href);
});

test('QR actions keep the original encoding and copy actions use Chinese', () => {
    const {N, context} = renderers(urls[0], names[0]);
    const copies = [], codes = [];
    N.copy = value => copies.push(value);
    N.qr = value => codes.push(value);
    N.modal = () => ({querySelector: () => ({})});
    N.toast = () => { throw new Error('Unexpected missing-subscription warning'); };
    vm.runInNewContext(nini.match(/  N.actions\['copy-sub'\]=[^\n]+/)[0], context);
    vm.runInNewContext(nini.match(/  N.actions\['subscription-qr'\]=[^\n]+/)[0], context);
    N.actions['copy-sub']();
    N.actions['subscription-qr']();
    assert.deepEqual(copies, [urls[0] + '#' + names[0]]);
    assert.deepEqual(codes, [urls[0] + '#' + encodeURIComponent(names[0])]);
    assert.match(legacy, /f\(\)\(this\.subscriptionURL\("copy"\)\)/);
    assert.match(legacy, /value: this\.subscriptionURL\("qr"\)/);
});

test('unsafe and missing URLs do not become named subscriptions', () => {
    for (const url of ['', 'javascript:alert(1)', 'data:text/plain,abc']) {
        const result = renderers(url, 'fixture');
        assert.equal(result.modern, '');
        assert.equal(result.old, '');
        assert.equal(result.modernCopy, '');
        assert.equal(result.oldCopy, '');
    }
});
