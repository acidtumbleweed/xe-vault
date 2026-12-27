// node --test tests/js/*.test.mjs: the document rules (public/js/document.js), as the PHP Store's tests checked them.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as d from '../../public/js/document.js';
import { ready, utf8 } from '../../public/js/format.js';
import { clock } from '../../public/js/clock.js';

await ready;
let now = '2026-12-20T10:00:00Z';
clock.now = () => new Date(now);
const titles = (data) => data.entries.map((e) => e.title);
const names = (list) => list.map((x) => x.name);

test('entries: added, cleaned, replaced, deleted', () => {
  let data = d.blank();
  assert.throws(() => d.putEntry(data, { title: '  ' }), /title/);
  let r = d.putEntry(data, { title: ' GitHub\t', username: 'me@example.com', password: ' p4ss word ', url: 'https://github.com', notes: 'line one\r\nline two', category: 'nope' });
  data = r.data;
  assert.equal(data.entries.length, 1);
  const e = data.entries[0];
  assert.equal(r.id, e.id);
  assert.match(e.id, /^[0-9a-f]{12}$/);
  assert.equal(e.title, 'GitHub', 'trimmed, control characters gone');
  assert.equal(e.password, ' p4ss word ', 'a password is kept as typed');
  assert.equal(e.notes, 'line one\nline two');
  assert.equal(e.category, null, 'an unknown category is none');
  assert.equal(e.created, '2026-12-20T10:00:00Z');
  assert.equal(e.updated, '2026-12-20T10:00:00Z');
  assert.deepEqual(Object.keys(e), ['id', 'title', 'username', 'password', 'url', 'notes', 'category', 'created', 'updated']);
  now = '2026-12-20T10:01:00Z';
  r = d.putEntry(data, { id: e.id, title: 'GitHub', username: 'me@example.com', password: 'new one', created: '1999-01-01T00:00:00Z' });
  assert.equal(r.data.entries.length, 1, 'replaced, not added');
  assert.equal(r.data.entries[0].password, 'new one');
  assert.equal(r.data.entries[0].created, '2026-12-20T10:00:00Z', 'created is kept from the old one');
  assert.equal(r.data.entries[0].updated, '2026-12-20T10:01:00Z');
  assert.equal(data.entries[0].password, ' p4ss word ', 'the document given isn\'t touched');
  data = r.data;
  r = d.putEntry(data, { id: 'abcdefabcdef', title: 'Mail' });
  assert.equal(r.data.entries.length, 2, 'an unknown id adds');
  assert.equal(r.data.entries[1].username, '');
  data = r.data;
  assert.deepEqual(d.parse(d.serialize(data)), data, 'what is written is what is read');
  assert.ok(utf8.decode(d.serialize(data)).startsWith('{"format":"xe-vault v2","categories":[],"entries":[{"id":"'));
  const long = d.putEntry(data, { title: 't'.repeat(200), password: 'p'.repeat(2000) }).data.entries[2];
  assert.equal(long.title.length, 120);
  assert.equal(long.password.length, 1000);
  data = d.deleteEntry(data, e.id);
  assert.deepEqual(titles(data), ['Mail']);
  assert.throws(() => d.deleteEntry(data, e.id), /no such password/);
  now = '2026-12-20T10:00:00Z';
});

test('categories: made, unique by name, renamed, deleted (their passwords and files stay)', () => {
  let data = d.blank();
  assert.throws(() => d.putCategory(data, { name: '' }), /name/);
  let r = d.putCategory(data, { name: ' Work ' }); data = r.data; const work = r.id;
  r = d.putCategory(data, { name: 'Home' }); data = r.data; const home = r.id;
  assert.throws(() => d.putCategory(data, { name: 'work' }), /already/);
  r = d.putCategory(data, { id: work, name: 'Office' });
  assert.deepEqual(names(r.data.categories), ['Office', 'Home']);
  assert.equal(r.id, work);
  data = r.data;
  assert.throws(() => d.putCategory(data, { id: home, name: 'office' }), /already/);
  data = d.putCategory(data, { id: home, name: 'Home' }).data;
  data = d.putEntry(data, { title: 'Jira', category: work }).data;
  data = d.putEntry(data, { title: 'Router', category: home }).data;
  data = d.addFileLine(data, { name: 'plan.pdf', size: 10, category: work }).data;
  data = d.deleteCategory(data, work);
  assert.deepEqual(names(data.categories), ['Home']);
  assert.deepEqual(data.entries.map((e) => e.category), [null, home], 'its password stays, with no category');
  assert.equal(data.files[0].category, null, 'and so does its file');
  assert.throws(() => d.deleteCategory(data, work), /no such category/);
});

test('the document: odd parts from the drive are dropped, other formats are read or refused', () => {
  const data = d.clean({
    categories: [{ id: 'abcdefabcdef', name: 'Good' }, { id: '../x', name: 'Bad id' }, { id: 'abcdefabcdef', name: 'Twice' }, 'junk', { id: '0123456789ab', name: '' }],
    entries: [{ id: '0123456789ab', title: 'Fine', category: 'abcdefabcdef', extra: 'dropped' }, { id: '0123456789ab', title: 'Same id' }, { id: 'aaaaaaaaaaaa', title: '' }, 'junk', { id: 'bbbbbbbbbbbb', title: 'Lost category', category: '0123456789ab' }],
    files: [{ id: 'cccccccccccc', name: 'ok.txt', size: '12', type: 'text/plain' }, { id: 'dddddddddddd', name: '' }, { id: 'bad', name: 'x' }],
  });
  assert.deepEqual(names(data.categories), ['Good']);
  assert.deepEqual(titles(data), ['Fine', 'Lost category']);
  assert.equal(data.entries[0].category, 'abcdefabcdef');
  assert.equal(data.entries[1].category, null);
  assert.deepEqual(Object.keys(data.entries[0]), ['id', 'title', 'username', 'password', 'url', 'notes', 'category', 'created', 'updated']);
  assert.deepEqual(data.files.map((f) => [f.id, f.size]), [['cccccccccccc', 12]], 'a line without a name is dropped (reconcile reads the item back in)');
  // What xe-vault 0.1 wrote (no files) still opens; something else under the name does not.
  const old = d.parse(utf8.encode('{"format":"xe-vault passwords v1","categories":[],"entries":[{"id":"0123456789ab","title":"Old"}]}'));
  assert.deepEqual([titles(old), old.files], [['Old'], []]);
  assert.throws(() => d.parse(utf8.encode('{"format":"something else"}')), /in a form this xe-vault reads/);
  assert.throws(() => d.parse(utf8.encode('not json')), /in a form this xe-vault reads/);
  assert.throws(() => d.parse(utf8.encode('[1,2]')), /in a form this xe-vault reads/);
});

test('files: a line with the item\'s facts, renamed (the bytes stay), deleted; a file item\'s bytes', () => {
  let data = d.blank();
  let r = d.addFileLine(data, { name: ' tax return 2025.pdf ', type: 'application/pdf', size: 16, category: 'nope' });
  data = r.data;
  const f = data.files[0];
  assert.equal(r.file, f);
  assert.deepEqual(Object.keys(f), ['id', 'name', 'size', 'type', 'notes', 'category', 'added', 'updated']);
  assert.deepEqual([f.name, f.size, f.type, f.category, f.added], ['tax return 2025.pdf', 16, 'application/pdf', null, '2026-12-20T10:00:00Z']);
  r = d.addFileLine(data, { name: 'photo.PNG', size: 308 });
  data = r.data;
  assert.equal(data.files[1].type, 'image/png', 'a type from the name when none is given');
  const photo = data.files[1].id;
  assert.throws(() => d.addFileLine(data, { name: '', size: 1 }), /name/);
  assert.throws(() => d.addFileLine(data, { name: 'big.bin', size: d.MAX_FILE + 1 }), /20 MB at most; this one is 20 MB/);
  now = '2026-12-20T10:01:00Z';
  r = d.putCategory(data, { name: 'Work' }); data = r.data; const work = r.id;
  r = d.putFile(data, { id: photo, name: 'holiday/2025\\sea.png', notes: ' the sea \n', category: work, size: 5, type: 'text/plain' });
  data = r.data;
  const g = data.files[1];
  assert.deepEqual([g.name, g.notes, g.category, g.size, g.type, g.added, g.updated],
    ['holiday_2025_sea.png', 'the sea', work, 308, 'image/png', '2026-12-20T10:00:00Z', '2026-12-20T10:01:00Z']);
  assert.throws(() => d.putFile(data, { id: photo, name: '  ' }), /name/);
  assert.throws(() => d.putFile(data, { id: 'abcdefabcdef', name: 'x' }), /no such file/);
  data = d.deleteFileLine(data, photo);
  assert.deepEqual(names(data.files), ['tax return 2025.pdf']);
  assert.throws(() => d.deleteFileLine(data, photo), /no such file/);
  assert.throws(() => d.fileLine(data, photo), /no such file/);
  now = '2026-12-20T10:00:00Z';
  // The item's bytes: a JSON line, then the file as it is.
  const bytes = new Uint8Array([0x89, 0x50, 0x4e, 0x47, 10, 0, 255]);
  const item = d.fileItem('photo.PNG', 'image/png', bytes);
  assert.equal(utf8.decode(item.subarray(0, item.indexOf(10))), '{"format":"xe-vault file v1","name":"photo.PNG","type":"image/png","size":7}');
  const p = d.parseFileItem(item);
  assert.deepEqual(p.head, { format: 'xe-vault file v1', name: 'photo.PNG', type: 'image/png', size: 7 });
  assert.deepEqual([...p.data], [...bytes]);
  assert.throws(() => d.parseFileItem(utf8.encode('no header here')), /isn't a file xe-vault put there/);
  assert.throws(() => d.parseFileItem(utf8.encode('{"format":"other"}\nx')), /isn't a file xe-vault put there/);
  assert.deepEqual([d.itemName('abcdefabcdef'), d.fileId('file-abcdefabcdef'), d.fileId('passwords'), d.fileId('file-xyz')], ['file-abcdefabcdef', 'abcdefabcdef', null, null]);
});

test('files: the index and the items in the vault are put in step', async () => {
  let data = d.blank();
  const a = d.addFileLine(data, { name: 'a.txt', type: 'text/plain', size: 3 }); data = a.data;
  const b = d.addFileLine(data, { name: 'b.txt', type: 'text/plain', size: 3 }); data = b.data;
  const open = async (id) => {
    if (id === b.file.id) return { head: { name: 'b.txt', type: 'text/plain', size: 3 }, meta: { saved: '2026-12-19T09:00:00Z' } };
    throw new Error('not ours');
  };
  // The item of a file is gone (deleted in xe-agent's window): its line goes.
  let r = await d.reconcile(data, [b.file.id], open);
  assert.deepEqual(names(r.files), ['b.txt']);
  // The document lost a line: the item is read back in under its own name, dated when it was saved.
  r = await d.reconcile(d.blank(), [b.file.id], open);
  assert.deepEqual(r.files.map((f) => [f.id, f.name, f.size, f.type, f.added]), [[b.file.id, 'b.txt', 3, 'text/plain', '2026-12-19T09:00:00Z']]);
  // An item under a file's name that isn't ours is left alone.
  r = await d.reconcile(data, [a.file.id, b.file.id, 'abcdefabcdef'], open);
  assert.deepEqual(names(r.files), ['a.txt', 'b.txt']);
});

test('sizes and types for people', () => {
  assert.deepEqual([0, 1, 2, 1536, 9.95 * 1024, 10 * 1024, 2.5 * 1048576, 15 * 1048576].map(d.sizeText),
    ['0 bytes', '1 byte', '2 bytes', '1.5 KB', '10 KB', '10 KB', '2.5 MB', '15 MB']);
  assert.deepEqual(['X.Jpg', 'noext', 'a.tar.gz', '.bashrc', 'dir.v1/file'].map(d.typeOf),
    ['image/jpeg', 'application/octet-stream', 'application/gzip', 'application/octet-stream', 'application/octet-stream']);
});

test('merge: two copies made one, the newer record winning, deletions remembered, same-named categories joined, files planned', () => {
  const at = (t) => { now = t; };
  const ids = (list) => list.map((r) => r.id).sort();
  at('2026-12-20T10:00:00Z');
  let a = d.blank();
  let r = d.putEntry(a, { title: 'GitHub', password: 'one' }); a = r.data; const gh = r.id;
  r = d.putEntry(a, { title: 'Bank', password: 'b1' }); a = r.data; const bank = r.id;
  r = d.putEntry(a, { title: 'Old', password: 'o' }); a = r.data; const old = r.id;
  r = d.addFileLine(a, { name: 'a.txt', size: 3 }); a = r.data; const fa = r.file.id;
  r = d.addFileLine(a, { name: 'shared.pdf', size: 9 }); a = r.data; const fs = r.file.id;
  // b is a copy of a at this point.
  let b = d.clean(JSON.parse(JSON.stringify(a)));
  // Then each side changes on its own: a at 11:00, b at 11:30.
  at('2026-12-20T11:00:00Z');
  const workA = '0000000000aa';
  a = d.clean({ ...a, categories: [{ id: workA, name: 'Work' }] });                          // a makes "Work"
  a = d.putEntry(a, { id: gh, title: 'GitHub', password: 'one', category: workA }).data;    // and files GitHub under it
  a = d.putEntry(a, { id: bank, title: 'Bank', password: 'b2' }).data;                      // edits Bank
  a = d.deleteEntry(a, old);                                                                 // deletes Old
  a = d.deleteFileLine(a, fs);                                                               // deletes shared.pdf
  at('2026-12-20T11:30:00Z');
  const workB = 'ffffffffffbb';
  b = d.clean({ ...b, categories: [{ id: workB, name: 'work' }] });                          // b makes its own "work"
  b = d.putEntry(b, { id: gh, title: 'GitHub', password: 'two', category: workB }).data;    // edits GitHub, under it: newer than a's
  b = d.putEntry(b, { id: bank, title: 'Bank', password: 'b3' }).data;                      // edits Bank: newer than a's
  b = d.putEntry(b, { id: old, title: 'Old', password: 'o2' }).data;                        // edits Old: newer than a's deletion
  r = d.putEntry(b, { title: 'Mail', password: 'm', category: workB }); b = r.data;         // a new one
  r = d.addFileLine(b, { name: 'b.txt', size: 4 }); b = r.data; const fb = r.file.id;      // a new file
  at('2026-12-20T12:00:00Z');
  const m = d.merge(a, b);
  const titles = Object.fromEntries(m.data.entries.map((e) => [e.title, e]));
  assert.deepEqual(Object.keys(titles).sort(), ['Bank', 'GitHub', 'Mail', 'Old']);
  assert.equal(titles.Bank.password, 'b3', 'the newer edit wins');
  assert.equal(titles.Bank.updated, '2026-12-20T11:30:00Z');
  assert.equal(titles.GitHub.password, 'two');
  assert.equal(titles.Old.password, 'o2', 'edited after the other side deleted it: it comes back');
  assert.equal(m.data.removed.entries[old], undefined, 'and its tombstone goes');
  assert.deepEqual(ids(m.data.files), [fa, fb].sort(), 'shared.pdf stays deleted (nobody changed it after)');
  assert.equal(m.data.removed.files[fs], '2026-12-20T11:00:00Z', 'remembered, so it doesn\'t come back from b');
  assert.deepEqual(m.a, { add: [fb], remove: [] }, 'a needs b.txt from b');
  assert.deepEqual(m.b, { add: [], remove: [fs] }, 'b has a.txt from the copy; it must drop shared.pdf');
  assert.deepEqual(m.data.categories, [{ id: workA, name: 'Work', updated: '2026-12-20T11:00:00Z' }], 'Work and work became one: the smaller id');
  assert.equal(titles.GitHub.category, workA, 'GitHub (b\'s version) moved to it');
  assert.equal(titles.GitHub.updated, '2026-12-20T12:00:00Z', 'a moved record is a change, dated now');
  assert.equal(titles.Mail.category, workA);
  assert.equal(m.data.removed.categories[workB], '2026-12-20T12:00:00Z', 'the other category is a deletion, dated now');
  // The same from the other side.
  const m2 = d.merge(b, a);
  assert.deepEqual(m2.data, m.data, 'the same document whichever side is a');
  assert.deepEqual([m2.a, m2.b], [m.b, m.a]);
  // Merging the result with either side again changes nothing.
  assert.deepEqual(d.merge(m.data, b).data, m.data);
  assert.deepEqual(d.merge(m.data, a).data, m.data);
  // diff, for the words to the person.
  assert.deepEqual(d.diff(a, m.data), { entries: { added: 2, changed: 2, removed: 0 }, files: { added: 1, changed: 0, removed: 0 }, categories: { added: 0, changed: 0, removed: 0 } }, 'from a\'s side: Mail and Old added, Bank and GitHub changed, b.txt added');
  assert.deepEqual(d.diff(b, m.data), { entries: { added: 0, changed: 2, removed: 0 }, files: { added: 0, changed: 0, removed: 1 }, categories: { added: 1, changed: 0, removed: 1 } }, 'from b\'s: GitHub and Mail moved, shared.pdf gone, work replaced by Work');
  // A deleted record put again is a new record (a new id): the deletion stays remembered for the old one.
  let c = d.deleteEntry(m.data, gh);
  assert.equal(c.removed.entries[gh], '2026-12-20T12:00:00Z');
  r = d.putEntry(c, { id: gh, title: 'GitHub again' }); c = r.data;
  assert.notEqual(r.id, gh);
  assert.equal(c.removed.entries[gh], '2026-12-20T12:00:00Z');
  // Tombstones are cleaned too: a year old they go, odd ones go, and one for a record that is here goes.
  const cl = d.clean({ entries: [{ id: 'aaaaaaaaaaaa', title: 'Here' }], removed: { entries: { aaaaaaaaaaaa: '2026-12-20T09:00:00Z', bbbbbbbbbbbb: '2025-12-01T00:00:00Z', cccccccccccc: '2026-12-20T09:00:00Z', 'bad id': '2026-12-20T09:00:00Z', dddddddddddd: 'yesterday' }, junk: 1 }, sync: { url: ' https://vault.example.com ' } });
  assert.deepEqual(cl.removed, { entries: { cccccccccccc: '2026-12-20T09:00:00Z' }, files: {}, categories: {} });
  assert.deepEqual(cl.sync, { url: 'https://vault.example.com' });
  assert.deepEqual(d.parse(d.serialize(m.data)), m.data, 'written and read back the same, tombstones and all');
  assert.deepEqual(d.parse(utf8.encode('{"format":"xe-vault v2","categories":[],"entries":[],"files":[]}')), d.blank(), 'a document from before tombstones reads as blank');
  at('2026-12-20T10:00:00Z');
});
