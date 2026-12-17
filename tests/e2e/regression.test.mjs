// Regressions for bugs found in the 1.0.6 audit, plus the 1.1.0 features, on real WordPress + MariaDB.
import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { up } from './env.mjs';
import { wpctl, exportSite, importArchive, diffFingerprints, readWpress } from './driver.mjs';
import { TMP, MB, logMark, pluginIssuesSince } from './helpers.mjs';

const { live, demo, prefix } = await up({ fresh: true });
wpctl(live.root, 'fixture', '1', '1');
const seeded = wpctl(live.root, 'awkward');
assert.equal(seeded.error, undefined, seeded.error);

const php = (site, code) => wpctl(site.root, 'eval', code);
const inUploads = (site, ...p) => path.join(site.root, 'wp-content/uploads', ...p);
const inContent = (site, ...p) => path.join(site.root, 'wp-content', ...p);
const backups = (site) => fs.readdirSync(inContent(site, 'shm-backups')).filter((f) => f.endsWith('.wpress'));
/** Make every step give up after 1 ms, so everything has to resume over and over. */
const slice = (site, on) => {
  const file = inContent(site, 'mu-plugins/zz-slice.php');
  if (on) fs.writeFileSync(file, "<?php\nadd_filter( 'shm_completed_timeout', function () { return 0.001; } );\n");
  else fs.rmSync(file, { force: true });
};
const tablesOnly = (fp) => ({ tables: fp.tables, files: {} });
const file = path.join(TMP, 'awkward.wpress');
let beforeImport;

test('export and import cut into thousands of requests, every unfinished one sent twice, change nothing', async () => {
  php(demo, "update_option('blog_public', '0'); return true;");
  php(demo, "wp_insert_post(array('post_title' => 'only on demo', 'post_status' => 'publish')); return true;");
  beforeImport = demo.fingerprint();
  const mFrom = logMark(live), mTo = logMark(demo);
  slice(live, true);
  slice(demo, true);
  let ex, im;
  try {
    ex = await exportSite(live, file, {}, { replay: true });
    im = await importArchive(demo, file, { chunk: 4 * MB, replay: true });
  } finally { slice(live, false); slice(demo, false); }
  assert.ok(ex.replays > 20, `export must really have been interrupted (${ex.replays})`);
  assert.ok(im.replays > 20, `import must really have been interrupted (${im.replays})`);
  assert.deepEqual([ex.noise, im.noise], [[], []]);
  const source = live.fingerprint();
  const target = demo.fingerprint();
  const diffs = diffFingerprints(source, target).filter((d) => !/zz-slice|wp-content\/options|\{\{P\}\}options/.test(d));   // blog_public differs on purpose
  assert.deepEqual(diffs, []);
  assert.deepEqual(pluginIssuesSince(live, mFrom), []);
  assert.deepEqual(pluginIssuesSince(demo, mTo), []);
});

test('rows that quote a transient name, and the row with id 0, arrive', () => {
  const rows = php(demo, "return array($wpdb->get_var(\"SELECT post_content FROM $wpdb->posts WHERE post_title = 'Snippet'\"), $wpdb->get_var(\"SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = '_snippet'\"), $wpdb->get_results(\"SELECT id, v, twice FROM {$wpdb->prefix}shm_ids ORDER BY id\", ARRAY_N));");
  assert.match(rows[0], /'_transient_demo'/);
  assert.equal(rows[1], "'_site_transient_demo");
  assert.deepEqual(rows[2], [['0', 'zero', '4'], ['1', 'one', '3']]);
});

test('files named "0" or ending in a space arrive; symlink loops and other plugins\' backups are not packed', () => {
  assert.equal(fs.readFileSync(inUploads(demo, 'odd/0'), 'utf8'), 'a file named zero');
  assert.equal(fs.readFileSync(inUploads(demo, 'odd/trailing space '), 'utf8'), 'trailing space');
  assert.equal(fs.readFileSync(inUploads(demo, 'odd/zzz-after.txt'), 'utf8'), 'listed after them');
  const names = readWpress(file).map((e) => e.path);
  assert.ok(!names.some((n) => n.includes('loop/')), 'the loop must not be followed');
  assert.ok(!names.some((n) => n.startsWith('updraft/')), 'UpdraftPlus backups stay behind');
});

test('the destination keeps its "discourage search engines" setting', () => {
  assert.equal(php(demo, "return get_option('blog_public');"), '0');
});

test('the database from before the import was saved, and restoring it brings it back', async () => {
  const found = php(demo, "return get_option('shm_backups_labels');");
  const [name] = Object.entries(found).find(([, label]) => /^Database before import/.test(label));
  assert.ok(backups(demo).includes(name), `${name} must exist in shm-backups`);
  await importArchive(demo, null, { restore: name });
  // every table that existed is back as it was (tables the import added stay: the importer never drops extras)
  const diffs = diffFingerprints(tablesOnly(beforeImport), tablesOnly(demo.fingerprint())).filter((d) => !d.startsWith('table only in target'));
  assert.deepEqual(diffs, []);
});

test('export options: inactive plugins and cache left out, a folder shared with an active plugin kept', async () => {
  const out = path.join(TMP, 'slim.wpress');
  await exportSite(live, out, { 'options[no_inactive_plugins]': 1, 'options[no_cache]': 1 });
  const names = readWpress(out).map((e) => e.path);
  assert.ok(names.includes('plugins/shm-two/on.php'), 'the active plugin sharing a folder must travel');
  assert.ok(!names.some((n) => n.startsWith('plugins/shm-idle/')), 'inactive plugin left out');
  assert.ok(!names.some((n) => n.startsWith('cache/')), 'cache left out');
});

test('different table prefix: settings that merely start with wp_ keep their names', async () => {
  const out = path.join(TMP, 'prefix.wpress');
  await exportSite(live, out);
  await importArchive(prefix, out, { chunk: 4 * MB });
  const got = php(prefix, "return array(get_option('wp_mail_smtp'), (bool) get_option('abc_user_roles'), (bool) get_option('wp_user_roles'));");
  assert.deepEqual(got, [{ from: 'hello' }, true, false]);
});

test('addresses are only replaced where they end', async () => {
  php(live, "update_option('shm_near', array(home_url() . '0/other', 'me@127.0.0.1.example', home_url() . '/page')); return true;");
  const out = path.join(TMP, 'near.wpress');
  await exportSite(live, out);
  await importArchive(demo, out, { chunk: 4 * MB });
  assert.deepEqual(php(demo, "return get_option('shm_near');"), [`${live.url}0/other`, 'me@127.0.0.1.example', `${demo.url}/page`]);
});

test('a row bigger than the server accepts stops the import before anything changes', async () => {
  const out = path.join(TMP, 'big.wpress');
  await exportSite(live, out);
  const old = php(demo, "return $wpdb->get_var('SELECT @@GLOBAL.max_allowed_packet');");
  fs.writeFileSync(inUploads(demo, 'odd/0'), 'must survive');
  const before = demo.fingerprint();
  php(demo, "$wpdb->query('SET GLOBAL max_allowed_packet = 2097152'); return true;");
  try {
    await assert.rejects(importArchive(demo, out, { chunk: 1 * MB }), /max_allowed_packet/);
  } finally { php(demo, `$wpdb->query('SET GLOBAL max_allowed_packet = ${Number(old)}'); return true;`); }
  assert.deepEqual(diffFingerprints(before, demo.fingerprint()), []);
});

test('a storage name such as ".." is refused and deletes nothing', async () => {
  const before = fs.readdirSync(inContent(demo)).sort();
  for (const storage of ['..', '.', 'a/..']) {
    for (const [action, priority] of [['shm_export', 300], ['shm_import', 400]]) {
      await fetch(demo.ajax(action), { method: 'POST', body: new URLSearchParams({ secret_key: demo.key, storage, priority, shm_manual_import: 1, shm_manual_export: 1 }) });
    }
  }
  assert.deepEqual(fs.readdirSync(inContent(demo)).sort(), before);
  assert.ok(fs.existsSync(inContent(demo, 'plugins/sharad-site-migrator')));
});
