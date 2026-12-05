# Legacy-site upgrade regression

Roadmap 4.10. One command takes an older bilingual site from the official v2.3.3 package to the target candidate
through the administrator's normal online upgrade. The same browser scenarios run on both sides of the upgrade.

1. **Packages.** Checks the SHA-256 of the v2.3.3 ZIP and of the target full and delta packages. Reads
   `config/provenance.php` from both ZIPs and checks the source and target commits.
2. **Legacy site.** Installs the v2.3.3 ZIP on a throwaway MySQL instance (own datadir, own port, `lur_*`
   databases). Then `fixture.php seed` writes the representative legacy data:
   - zh-CN default plus English.
   - Linked English and Chinese About pages. Each is published twice and has `content_revisions` history.
   - The Chinese draft repeats a section with seven duplicate node IDs (an older editor copied sections without new
     IDs) and uses a protected style preset on a free site.
   - A bilingual homepage with bound and unbound FAQ, testimonials, CTA elements and home blocks. It is published
     twice, so `home_blox_history` has entries.
   - The script then takes a snapshot of every table and setting, plus a SQL dump.
3. **Reproduction on v2.3.3.** Clones the files and database to a second site and runs the scenarios there. This
   records which failures happen before the upgrade.
4. **Upgrade.** `upgrade-ui.js` drives the normal admin upgrade on the original site:
   1. 在线升级: the page checks for updates on load.
   2. 一键升级到 vX: chunked download with signature check, backup with database dump, unpack, batched overwrite,
      finalize and health check.
   3. 下一步：升级数据库.
   4. 执行升级 on the database upgrade page.
   5. Then it checks that nothing is pending.

   After the upgrade the harness checks the stored data. The About drafts, published snapshots and revisions, and the
   homepage draft, published document and history must be byte-identical. No existing table row may change. The only
   settings that may change are upgrade bookkeeping.

   One table change is expected: `admin_menu_usage` (the dashboard's 最近使用 list) counts every visit the signed-in
   admin makes to a page with a sidebar entry, and the rehearsal opens 在线升级 and the database upgrade page. The harness
   accepts that table only when every changed row belongs to the upgrading admin and names an admin page the rehearsal
   loaded. Any other change to it, or to any other table, still fails.
5. **Upgraded site.** Runs the same scenarios again.

## Scenarios

- `about-scenario.js`: legacy duplicate IDs and a blank canvas.
  1. English About editor → 中文 from the language menu → canvas.
  2. 预览.
  3. Edit the nested text through the structure tree and the rich-text dialog → 保存草稿.
  4. Reopen twice, checking for unique and stable IDs, the protected style, and that the English draft and both
     published versions are untouched.
  5. Publish the Chinese draft and check both anonymous pages.
- `home-scenario.js`: homepage language isolation. Covers Company Introduction, FAQ, Testimonials and CTA, edited in
  the sidebar one language at a time:
  - Round A: English.
  - Round B: Chinese.
  - Round C: an English draft is left pending while Chinese publishes.

  Each round saves, switches language, reopens, previews and publishes. It compares the stored draft and published
  documents and the anonymous `/` and `/en/` pages, including the language fallback.
- `slider-scenario.js`: the homepage top Slider (the `banner` home block). `fixture.php slider-seed` puts it first on
  the homepage, following Banner management, and gives the first Chinese and English banner records different desktop
  and mobile images. Both modes under 轮播内容 are covered:
  - 同步轮播图管理: the Chinese and English records edited in Banner management.
  - 本页独立轮播, set up from the Chinese editor with one slide added on the page, which has no English record. English
    edits the title and button URL of slide 1, whose URL is the same in both languages, and of the added slide. Then
    Chinese edits the same fields.
  - Back to 同步轮播图管理, then a slide edited from the English editor. That switches the block to 本页独立轮播.

  Each round saves, switches language, reopens, previews the draft and publishes. It compares the stored documents and
  the slides on the anonymous `/` and `/en/` pages. The desktop and phone image sources are recorded for each mode.

## Isolation

- Each site runs on PHP's built-in server with `allow_url_fopen=0`. Its curl requests go through `update-proxy.js`,
  which answers only `update.yikaicms.com` and refuses every other host.
- `update.yikaicms.com` is a copy of the real update API (`endpoint-fixture.php`) serving the local candidate.
  The candidate is signed with a one-off key, and the TLS certificate comes from a one-off CA (`make-keys.php`).
- Every successful update check also refreshes the language-pack index from
  `https://down.yikai.cn/soft/yikaicms/lang/index.json` (`LanguagePackSite::refreshIndex`). The proxy answers that one
  path on `down.yikai.cn` with the index this release would publish, built from
  `releases/lang/<target>/lang-packs-v<target>.json` and saved as `logs/lang-index.json`. Any other path there gets 404.
  The harness checks that the index was fetched and cached in `lang_pack_index`, and that no pack was downloaded: the
  sites use only bundled languages (zh-CN, en). If the index cannot be reached, the update check caches
  `{"packs":null}`, retries after an hour, and the upgrade is not affected.
- The site trusts the one-off key through `LICENSE_PUBKEY_B64` in its `config.php`, as the earlier upgrade rehearsals
  did.
- Nothing leaves 127.0.0.1. `fixture.php` refuses to run unless all of the following hold:
  - the `.lur-qa` marker exists;
  - the database is a `lur_*` database on 127.0.0.1;
  - the port is 33080 or higher;
  - `@@datadir` matches the instance this run started.

## Running

Set the environment listed at the top of `run.js`. The machine-specific values live with the internal release
evidence, not here. Then run:

```sh
node tests/upgrade/legacy-site/run.js --out <evidence-dir>
```

The evidence directory receives:

- `report.json`: every check, package hashes and provenance, the upgrade API trail, and the scenario results for both
  phases.
- `console.log`.
- `states/`: the stored-data snapshots at each step.
- `screens/`.
- `logs/`: PHP and MySQL server logs, plus the proxy and endpoint request logs.

The run exits with status 0 only if every harness check passes. Scenario results are reported per phase. On v2.3.3
they are expected to fail; that is the reproduction.

Development flags:

- `--keep=prepare`: stop after seeding and keep the sites running. A `session.json` is written in the temporary
  directory; create `stop` there to end the run.
- `--keep=upgrade`: the same, but stop after the upgrade.
- `--skip-repro`: skip the v2.3.3 reproduction.
- `--keep-files`: keep the temporary directory.
