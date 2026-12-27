// node --test tests/js/*.test.mjs: two copies of the vault made one (public/js/sync.js over document.js merge): both
// ways between two writable sides with different keys (files sealed again), one way from a side that can't be written,
// a side that changed meanwhile (409), and the words for the person.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as f from '../../public/js/format.js';
import * as d from '../../public/js/document.js';
import { sync, said, backendSide } from '../../public/js/sync.js';
import { filesBackend } from '../../public/js/backend-files.js';
import { clock } from '../../public/js/clock.js';

await f.ready;
let now = '2026-12-20T10:00:00Z';
clock.now = () => new Date(now);

/** An in-memory backend with the shape of backend.js: items by name, their `saved` from the facts line (as PHP lists them), 409 on a stale write. */
function memory() {
  const items = new Map();
  const savedOf = (text) => f.parseItem(text).meta.saved;
  const b = {
    items: async () => [...items].map(([name, text]) => ({ name, saved: savedOf(text), bytes: text.length })),
    getItem: async (drive, name) => { if (!items.has(name)) throw new Error(`no ${name}`); return items.get(name); },
    putItem: async (drive, name, text, was) => {
      const have = items.has(name) ? savedOf(items.get(name)) : '';
      if (was !== null && was !== have) { const e = new Error('Another window changed it meanwhile.'); e.status = 409; throw e; }
      items.set(name, text);
      return { name, saved: savedOf(text) };
    },
    deleteItem: async (drive, name) => { items.delete(name); },
    names: () => [...items.keys()].sort(),
  };
  return b;
}
/** A side's document, read back as the page would. */
async function docOf(backend, key) {
  const u = f.unseal(key, await backend.getItem('x', d.NAME));
  return d.parse(u.data);
}
const put = async (backend, key, data) => backend.putItem('x', d.NAME, f.seal(key, d.APP, d.NAME, d.LABEL, d.serialize(data)).text, null);
const putFile = async (backend, key, id, name, bytes) => backend.putItem('x', d.itemName(id), f.seal(key, d.APP, d.itemName(id), d.FILE_LABEL, d.fileItem(name, 'text/plain', bytes)).text, null);

test('both ways: the newer record wins, deletions hold, files cross sealed with the other key, both documents written', async () => {
  const kA = f.sodium.randombytes_buf(32);
  const kB = f.sodium.randombytes_buf(32);
  const A = memory();
  const B = memory();
  let a = d.blank();
  let r = d.putEntry(a, { title: 'GitHub', password: 'gh-1' }); a = r.data; const gh = r.id;
  r = d.putEntry(a, { title: 'Bank', password: 'b-1' }); a = r.data; const bank = r.id;
  r = d.addFileLine(a, { name: 'a.txt', size: 1 }); a = r.data; const fa = r.file.id;
  r = d.addFileLine(a, { name: 'gone.txt', size: 1 }); a = r.data; const fgone = r.file.id;
  let b = d.clean(JSON.parse(JSON.stringify(a)));
  now = '2026-12-20T11:00:00Z';
  a = d.putEntry(a, { id: gh, title: 'GitHub', password: 'gh-2' }).data;
  a = d.deleteFileLine(a, fgone);
  now = '2026-12-20T11:30:00Z';
  b = d.putEntry(b, { id: bank, title: 'Bank', password: 'b-2' }).data;
  r = d.addFileLine(b, { name: 'b.txt', size: 1 }); b = r.data; const fb = r.file.id;
  await put(A, kA, a);
  await putFile(A, kA, fa, 'a.txt', new Uint8Array([1]));
  await put(B, kB, b);
  await putFile(B, kB, fa, 'a.txt', new Uint8Array([1]));
  await putFile(B, kB, fgone, 'gone.txt', new Uint8Array([2]));
  await putFile(B, kB, fb, 'b.txt', new Uint8Array([3]));
  const steps = [];
  const out = await sync(backendSide('the drive', A, 'x', kA), backendSide('the web', B, 'x', kB), (t) => steps.push(t));
  assert.deepEqual(out.data.entries.map((e) => [e.title, e.password]).sort(), [['Bank', 'b-2'], ['GitHub', 'gh-2']]);
  assert.deepEqual(out.data.files.map((x) => x.name).sort(), ['a.txt', 'b.txt']);
  assert.deepEqual(A.names(), [d.itemName(fa), d.itemName(fb), d.NAME].sort(), 'b.txt came to A');
  assert.deepEqual(B.names(), [d.itemName(fa), d.itemName(fb), d.NAME].sort(), 'gone.txt left B');
  const onA = f.unseal(kA, await A.getItem('x', d.itemName(fb)));
  assert.deepEqual([...d.parseFileItem(onA.data).data], [3], 'sealed again with A\'s key');
  assert.deepEqual(await docOf(A, kA), out.data);
  assert.deepEqual(await docOf(B, kB), out.data);
  assert.equal(out.a.saved, (await A.items()).find((i) => i.name === d.NAME).saved);
  assert.deepEqual(out.a.diff.entries, { added: 0, changed: 1, removed: 0 });
  assert.deepEqual(out.a.files, { added: 1, removed: 0 });
  assert.deepEqual(out.b.files, { added: 0, removed: 1 });
  assert.equal(said(out.a, 'the drive'), 'On the drive: 1 password updated, 1 file added.');
  assert.equal(said(out.b, 'the web'), 'On the web: 1 password updated, 1 file removed.');
  assert.ok(steps.some((t) => /b\.txt to the drive/.test(t)), steps.join(' | '));
  // Again: nothing changes, and nothing is said.
  const again = await sync(backendSide('the drive', A, 'x', kA), backendSide('the web', B, 'x', kB));
  assert.deepEqual(again.data, out.data);
  assert.equal(said(again.a, 'the drive'), '');
  // A side that changed between the read and the write refuses: the sync says so and is run again.
  const stale = memory();
  const origPut = stale.putItem;
  stale.putItem = async (drive, name, text, was) => {
    if (name === d.NAME) { now = '2026-12-20T12:00:00Z'; await origPut('x', name, f.seal(kB, d.APP, d.NAME, d.LABEL, d.serialize(b)).text, null); }
    return origPut(drive, name, text, was);
  };
  await put(stale, kB, b);
  await assert.rejects(sync(backendSide('the drive', A, 'x', kA), backendSide('the web', stale, 'x', kB)), /changed it meanwhile/);
});

test('one way: files the browser was handed (a drive on a phone) into an account; the same key copies items as they are', async () => {
  const k = f.sodium.randombytes_buf(32);
  const web = memory();
  let drive = d.blank();
  let r = d.putEntry(drive, { title: 'Router', password: 'r-1' }); drive = r.data;
  r = d.addFileLine(drive, { name: 'plan.txt', size: 2 }); drive = r.data; const fp = r.file.id;
  const text = f.seal(k, d.APP, d.NAME, d.LABEL, d.serialize(drive)).text;
  const fileText = f.seal(k, d.APP, d.itemName(fp), d.FILE_LABEL, d.fileItem('plan.txt', 'text/plain', new Uint8Array([7, 7]))).text;
  const files = [new File([text], 'passwords.xev'), new File([fileText], `${d.itemName(fp)}.xev`), new File(['junk'], 'README.txt')];
  const fb = filesBackend(files);
  assert.equal(fb.hasHead, false);
  assert.equal(fb.count, 2);
  await assert.rejects(fb.head(), /vault\.json/);
  await assert.rejects(fb.putItem('x', 'passwords', 'x', null), /can read the drive/);
  await put(web, k, d.putEntry(d.blank(), { title: 'Mail', password: 'm' }).data);
  const out = await sync(backendSide('this account', web, 'x', k), backendSide('the drive', fb, 'x', k, false));
  assert.deepEqual(out.data.entries.map((e) => e.title).sort(), ['Mail', 'Router']);
  assert.deepEqual(web.names(), [d.itemName(fp), d.NAME].sort());
  assert.equal(await web.getItem('x', d.itemName(fp)), fileText, 'the same key: the item went across as it is');
  assert.equal(out.b.saved, null, 'the drive is not written');
  assert.deepEqual(out.b.files, { added: 0, removed: 0 });
  assert.equal(said(out.a, 'this account'), 'On this account: 1 password added, 1 file added.');
  // Items sealed with another key: a clear sentence.
  const other = filesBackend([new File([f.seal(f.sodium.randombytes_buf(32), d.APP, d.NAME, d.LABEL, d.serialize(d.blank())).text], 'passwords.xev')]);
  await assert.rejects(sync(backendSide('this account', web, 'x', k), backendSide('the drive', other, 'x', k, false)), /don't open with its key/);
});
