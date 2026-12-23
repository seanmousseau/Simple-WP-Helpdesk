# Dependencies

What we depend on, why, and the rules for adding more.

> **Default position:** hand-roll it. Every dependency is a future security update, breaking change, license review, and supply-chain risk. We add a dependency only when the value clearly outweighs the carrying cost.

---

## Runtime dependencies — PHP

Shipped inside `simple-wp-helpdesk/vendor/`. These travel with the plugin ZIP.

| Package | Purpose | Why we depend on it |
|---|---|---|
| `yahnis-elsts/plugin-update-checker` | GitHub-based auto-updater. Surfaces new releases in the WP plugin dashboard. | Re-implementing the WP update API surface for a private/GitHub-hosted plugin is non-trivial and security-sensitive. Mature, widely-used library. |
| (autoloader) `vendor/composer/*` | PSR-4 autoload for `SWH\` classes. | Generated, not a dependency in itself. |

That is the complete shipped dependency list. **Everything else is hand-rolled inside the plugin** — including:

- Token generation (uses WordPress's `wp_generate_password()`)
- Constant-time comparison (uses PHP core `hash_equals()`)
- Rate limiting (uses `wp_options` + our own keying scheme)
- Anti-spam verification (direct cURL calls to Google / Cloudflare APIs)
- Email template parsing (our own `swh_parse_template()`)
- File upload handling (WordPress's `wp_handle_upload()`)
- Sanitization / escaping (WordPress core)
- Cron scheduling (`wp_schedule_event`)

---

## Runtime dependencies — JavaScript

| Package | Version | License | Purpose | Notes |
|---|---|---|---|---|
| `chart.js` | 4.6.3 | MIT | Charts on the Reports page. | Vendored file at `simple-wp-helpdesk/assets/vendor/chartjs/chart.umd.min.js`, copied unchanged from the npm package. Loaded only on the Reports page. Until v4.2.0 it came from the jsDelivr CDN. **SHA256 (v4.6.3):** `aa7281a46b2bee72d57d87f710ff7d4e085b6c44681b0eb79556dd2513c96ea8`. Dependabot does not watch it: check for a new version with every minor release. |
| `redoc` | 2.5.2 | MIT | OpenAPI 3.1 viewer for **Tools → Helpdesk API Reference** (admin) and the Pages-rendered `docs/api-reference.html`. | Vendored bundle at `simple-wp-helpdesk/assets/vendor/redoc/redoc.standalone.js` (940KB minified). A second copy ships under `docs/assets/redoc.standalone.js` for the Pages site. No CDN and no web font — same security-model.md rationale as every other shipped asset. Conditional enqueue: loaded ONLY on the API Reference page (`tools_page_swh-api-reference`), never on the rest of wp-admin. **SHA256 (v2.5.2, patched):** `c3c3de310f4f7632717c3d584df6d267cbdabf9931eb0293ee27152b8b5f9fe4`. **Local patch:** upstream hard-codes the Redocly logo URL `https://cdn.redoc.ly/redoc/logo-mini.svg`; `bin/patch-redoc.sh` swaps it for an inline empty SVG `data:` URI in the plugin copy, copies it to `docs/assets/`, and fails if the string is not found exactly once (rerun it after every refresh, then update the SHA256). The admin page sets system font stacks in the `Redoc.init` theme so no Google Font is requested; `ApiReferencePageTest` and e2e section 82 guard both. **Upgrade cadence:** every minor release of Simple WP Helpdesk; refresh the bundle, update the SHA256 here, and re-validate `docs/openapi.yaml` against `npx @redocly/cli@2.97.0 lint` (the version pinned in `.github/workflows/php-tests.yml`). |

No other JS runtime dependencies. The JS source under `simple-wp-helpdesk/assets/src/` is plain ES modules; the build tool is dev-only.

---

## Development dependencies — PHP

Repo-root `composer.json` (`require-dev`):

| Package | Purpose |
|---|---|
| `phpunit/phpunit` ^9.6 | Unit test runner |
| `10up/wp_mock` ^1.0 | Stubbing WP functions in unit tests |
| `yoast/phpunit-polyfills` ^2.0 | PHPUnit cross-version compat |
| `wp-phpunit/wp-phpunit` ^6.0 | WP integration test scaffolding |
| `squizlabs/php_codesniffer` ^3.7 | PHPCS engine |
| `wp-coding-standards/wpcs` ^3.0 | WordPress Coding Standards ruleset |
| `dealerdirect/phpcodesniffer-composer-installer` ^1.0 | Auto-registers PHPCS rulesets |
| `szepeviktor/phpstan-wordpress` ^2.0 | PHPStan + WP stubs |
| `php-stubs/wordpress-stubs` ^7.2 | WP function/class stubs for static analysis |
| `doctrine/instantiator` ^1.5 | Indirect — PHPUnit + WP-Mock |
| Test fixtures downloaded, not packaged: WordPress core 6.9.12 tarball | Pinned by SHA-256 in `bin/install-wp-tests.sh`, fetched from wordpress.org, cached in `.cache/`. Used only by the integration suite, never shipped. Bump it with `wp-phpunit/wp-phpunit` (a unit test fails if they differ). |

---

## Development dependencies — JavaScript

Repo-root `package.json` (`devDependencies`):

| Package | Purpose |
|---|---|
| `@wordpress/scripts` ^37.3.0 | Build tooling for `simple-wp-helpdesk/assets/src/` → `dist/`. Wraps webpack, eslint, prettier. Needs Node 22.22.2+, 24.15+ or 26+. |

`@wordpress/compose` (used by the inbox drawer, 4.2.3) is a WP-core script handle (`wp-compose`, already loaded through `wp-components`). The build maps the import to the external, so it adds one handle to `admin-inbox.asset.php` and no npm package.

Entry points: `toast`, `admin-inbox`, `views-settings`, `theme-violet`, `portal-v2`, `reports-v2`.

Build: `npm run build` (or `make js-build`). Output is **committed** under `simple-wp-helpdesk/assets/dist/`.

---

## Test-tooling dependencies (out-of-band)

These don't ship with the plugin but are required for the test suites:

| Tool | Used by | Install |
|---|---|---|
| Docker + Docker Compose | `make test-docker`, `make e2e-docker` | system |
| Python 3.11+ | E2E test runner | system |
| Playwright (Python) | E2E suite | `pip install -r testing/requirements.txt` |
| MailHog | Email assertions in E2E | container (`docker-compose.test.yml`) |
| Mock webhook receiver | Outbound webhook E2E (sections 83–86) | container `webhook-receiver` (`docker-compose.test.yml`, `php:8.2.36-cli-alpine3.23`, the gate image's pinned tag; code in `docker/webhook-receiver/`) |
| Semgrep | SAST gate | `make semgrep` / Semgrep MCP server |
| `wp-cli` | Inside the test container | container |

---

## Rules for adding a dependency

Before adding any new dependency — runtime or dev — answer all four:

### 1. Can WordPress core do it?

If the answer is yes, use core. Examples we've stayed on core for:

- HTTP requests → `wp_remote_*`
- Cron → `wp_schedule_event`
- Options → `wp_options` via `get_option`/`update_option`
- Sanitization → `sanitize_*`
- Escaping → `esc_*`
- File uploads → `wp_handle_upload`
- Nonces → `wp_create_nonce`

### 2. Can PHP / browser core do it?

If yes, use core. Examples:

- Constant-time string comparison → `hash_equals()`
- Strong randomness → `random_bytes()` / WP's `wp_generate_password`
- JSON parsing → `json_encode` / `json_decode`
- Date math → `DateTimeImmutable`
- Form data → `fetch()` / `FormData` (no jQuery, no Axios)

### 3. Is the dependency at least as well-maintained as we are?

Check before adding:

- Last release within ~12 months?
- Active issue tracker (responses in days, not months)?
- License compatible with AGPL-3.0-or-later?
- No deprecation warnings in the latest version?

### 4. Does the value clearly outweigh the carrying cost?

A library that saves 50 LoC but adds 2,000 LoC of transitive deps and a yearly security-patch cycle is a bad trade. The bar is high. Be prepared to defend the trade-off in PR review.

### Approval

Adding a runtime dependency requires explicit user approval before the PR opens. Adding a dev dependency requires it to be called out in the release plan.

---

## Dependency hygiene

- **Dependabot is enabled.** Open Dependabot PRs are triaged at the start of every release cycle. Security advisories are merged inside the current cycle, not deferred.
- **npm `overrides` for vulnerable transitives.** When `@wordpress/scripts` ships a vulnerable transitive that upstream hasn't bumped yet, we use the `overrides` block in `package.json` to force a patched version. Old overrides can hold back a fix: `webpack-dev-server ^5.2.4` kept a critical advisory open after the build tool had moved to version 6. **Always verify the production build (`npm run build`) succeeds after adding an override** — these are dev tools so they don't ship, but they can break the build if the major bump is incompatible with how `@wordpress/scripts` invokes them. Drop an override once the upstream catches up. `@wordpress/scripts` stays on 37.3 (38 clears none of these). Current overrides (v4.2.3), each clearing Dependabot alerts with `npm audit` at 0. Overrides are scoped under their parent where that works, so they cannot touch an unrelated copy of the package; verify with `npm ls <pkg>` that exactly one patched version resolves:
  - `@wordpress/scripts` > `markdownlint-cli ^0.50.1` — no advisory of its own (alerts #154, #162, #164, #165 were on its `minimatch`, `js-yaml` and `smol-toml` dependencies, which 0.50.1 bumps: minimatch GHSA-c859-jr93-m5j4 and GHSA-g3hv-75wg-m249, js-yaml GHSA-r3ph-w7gj-g6xm, smol-toml GHSA-r4xh-jqrq-34v2). Parent: `@wordpress/scripts` 37.3 pins `markdownlint-cli ^0.49.1`. Drop when `@wordpress/scripts` ships `markdownlint-cli >= 0.50.1`.
  - `micromark-extension-math` > `katex ^0.18.2` — GHSA-238p-pmpm-9mq7 (alert #163, prototype pollution, fixed in 0.18.2). Parent: `micromark-extension-math` (via `markdownlint`). Drop when `micromark-extension-math` depends on `katex >= 0.18.2`.
  - `css-select` and `svgo` > `css-what ^8.1.0` — GHSA-2xp8-p559-r942, GHSA-9j36-46c5-8qff, GHSA-4x64-245j-54h4 (alerts #160, #159, #158, fixed in 8.1.0). Parents: `css-select` and `svgo` (both require it, via `@svgr/plugin-svgo`). Drop when `css-select` and `svgo` both depend on `css-what >= 8.1.0`.
  - `css-select` > `domutils ^4.1.0` (v4.3.0) — high CPU in `removeSubsets()` on deeply nested or wide documents (alerts #194, #197, #198, fixed in 4.1.0). Parent: `css-select` 5.2.2 (via `svgo` 3.3.5 > `@svgr/plugin-svgo`) requires `^3.0.1`. domutils 4 is ES-module-only; `css-select` 5 loads it with `require()`, which needs Node 22.12+ (CI uses 24). `make js-build` output is byte-identical and svgo's style inlining still works. Drop when `svgo` moves to `css-select >= 7`.
  - `glob ^14.0.6` (global) — GHSA-c6wh-w8c3-cv3g (alert #155, fixed in 14.0.6). Kept global because `glob` has many parents (Q8 decision); the build output is byte-identical after the bump. Drop when no parent resolves `glob < 14.0.6`.
- **Composer lockfile rule (v4.2.0).** `composer.lock` is committed and CI installs from it. `composer.json` sets `config.platform.php` to `8.1.0` (the lowest CI version), so the lock resolves versions that install on PHP 8.1, 8.2 and 8.3. Regenerate it only inside the `phptest` container (`docker compose -f docker-compose.test.yml run --rm --no-deps phptest "composer update --no-interaction --no-scripts"`), never on the host PHP, and commit the result in the same PR as any `composer.json` change. Run `composer audit --locked` before release.
- **How to bump the stubs.** Edit the `php-stubs/wordpress-stubs` constraint in `composer.json`, then run `docker compose -f docker-compose.test.yml run --rm --no-deps phptest "composer update php-stubs/wordpress-stubs --no-interaction --no-scripts"`. Check that `git diff composer.lock` touches only that package and `content-hash`. Run `make phpstan` and fix every new error in code (no baseline entries, no ignores), because a newer stubs release often tightens parameter types (v4.2.3 moved to ^7.2 this way). Commit `composer.json`, `composer.lock` and the code fixes together.
- **Pinned gate image (v4.2.0).** `docker/phptest/Dockerfile` pins the PHP patch + Alpine tag (`php:8.2.36-cli-alpine3.23`), composer (`2.11.4`), pcov (`1.0.12`) and Semgrep (`1.190.0`); transitive Python deps are hash-pinned in `docker/phptest/semgrep-requirements.txt` (regenerate deliberately; CI `semgrep.yml` installs the same file with `--require-hashes`), and the CI `openapi` job hash-pins PyYAML in `bin/requirements-openapi.txt`. Never use a floating `php:8.2-cli-alpine` tag: it moved to Python 3.14, which Semgrep's `ruamel.yaml.clib` cannot build against. Bump pins deliberately and verify by building the image.
- **Semgrep's transitive pins (v4.3.0, #672).** Semgrep pins `mcp`, `pyjwt`, `opentelemetry-*` and `wcmatch` itself, so a Dependabot alert on one of them cannot be fixed by bumping that package alone: `--require-hashes` installs fail when the set does not resolve. Move Semgrep and regenerate the whole file (steps in its header). Moving from 1.157.0 to 1.190.0 cleared 21 of 27 alerts. The other 6 are in packages Semgrep 1.190.0 still holds back: 5 in `mcp` (pinned `==1.29.0`, fixed in 1.30.0) and 1 in `wcmatch` (`~=8.3`). A second `wcmatch` alert, #193 (ReDoS with several `**`, fixed only in 13.0.0), opened on 2026-12-22. It can't be fixed either, because 1.190.0 is the latest Semgrep, which makes 7 to dismiss. They are to be dismissed as tolerable risk after maintainer approval: Semgrep is a gate tool that runs in the dev container and CI and never ships with the plugin, and the gate only runs `semgrep scan`, not its MCP server. Re-check them at each Semgrep bump. Known parser limit in 1.190.0: it cannot parse a PHP class constant named `NAMESPACE` (the three REST classes), so it reports a partial-parsing warning and skips that one declaration; the rest of each file is still scanned.
- **Lock file commits.** `composer.lock` and `package-lock.json` are committed. The plugin's bundled `vendor/` is committed (we ship from `main`; we don't `composer install` at runtime).
- **Audit before release.** As part of the `release → dev` documentation review (Gate 2), spot-check that this doc still matches reality. New deps must be added here in the same PR.

---

## Removed dependencies

If we ever drop a dependency, record it here:

| Package | Removed in | Replacement |
|---|---|---|
| _none yet_ | | |
