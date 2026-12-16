const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');
const root = path.resolve(__dirname, '../..');

for (const theme of ['NINI', 'default']) {
  test(`${theme} theme JavaScript parses in full`, () => {
    const dir = path.join(root, 'public/theme', theme);
    for (const name of fs.readdirSync(dir, { recursive: true })) {
      if (name.endsWith('.js')) new vm.Script(fs.readFileSync(path.join(dir, name), 'utf8'), { filename: name });
    }
  });
}

test('support module registers every page and keeps a complete community URL', () => {
  const N = { pages: {}, actions: {}, forms: {}, settings: { title: 'Fixture' }, theme: {},
    e: String, icon: () => '', button: () => '', card: () => '', on: Boolean };
  vm.runInNewContext(fs.readFileSync(path.join(root, 'public/theme/NINI/assets/v1/support.js'), 'utf8'), {
    window: { Nini: N, settings: { community_enabled: true }, addEventListener() {} },
  });
  assert.deepEqual(Object.keys(N.pages).sort(), ['community', 'knowledge', 'node', 'ticket', 'traffic']);
  for (const page of Object.values(N.pages)) {
    assert.equal(typeof page.load, 'function');
    assert.equal(typeof page.render, 'function');
  }
  const html = N.pages.community.render({}, { enabled: true });
  assert.match(html, /src="\/community\/index\.html\?client=nini&embedded=1&v=[a-f0-9]+"/);
});
