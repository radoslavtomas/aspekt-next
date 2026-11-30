# ASPEKT rebuild
## Scope and source of truth
This is the fresh application. The reference site is `/Users/rado/www/valet/aspekt`; its approved specification set lives under that repository's `specs/`. Read relevant specifications before implementing. Do not edit the reference application's code or copy its `.env`, production dump, storage, credentials, tokens, or customer data.

Target PHP 8.4+, Laravel 13, Filament 5 staff administration, Inertia 3 SSR, Vue 3 strict TypeScript, and Tailwind 4. Preserve the reference site's appearance; no starter-kit redesign. Accounts/payments are future seams, not features to build now.

## Execution boundaries
- Local commits in this new repository and its worktrees are authorized; no pushes, PRs, production imports, or deployments. Every commit ends with `Co-Authored-By: Warp <agent@warp.dev>`.
- Modifying parallel agents use separate worktrees/branches from a committed integration base. Only the lead integrates; never touch sibling worktrees.
- Synthetic data only. No outbound mail/newsletter calls. Do not read `.env` secrets or print generated keys/recovery secrets/passwords. Provision no real staff identities automatically.
- Approved staff roles: Administrator, Editor, Order Manager, with required MFA. Restrict staff/configuration to Administrator; editorial/catalog/media to Editor or Administrator; orders to Order Manager or Administrator. Unassigned/inactive identities fail closed. Detailed feature permissions and legacy assignments need explicit review.
- No production data migrations or unresolved business-rule guesses. Staff recovery must not silently bypass MFA/authorization.

## Validation
Use tests before implementation and update this guide with actual configured commands. Tests must enforce testing environment, isolated database/storage/cache/session, faked mail/providers, no inherited production URLs/configuration, and disabled SSR network requests unless explicitly isolated.

Typecheck separately from builds. Add backend feature/security/authorization tests, Vue component/SSR isolation tests, client+SSR+Filament builds, static analysis/style, and browser accessibility coverage. Never claim unrun tests passed.

## Executable foundation commands
- Runtime: PHP `^8.4`, Node `24.22.3` (`.nvmrc`); use locked `composer install`, `npm ci`. npm lifecycle scripts are disabled in `.npmrc`.
- Read `README.md` before local environment/database creation. Installs never generate keys, migrate or seed. Never run `migrate:fresh` outside the enforced test harness.
- `composer test` (or `vendor/bin/phpunit`) loads `tests/bootstrap.php` before Laravel and before `RefreshDatabase`. Never replace this with ad-hoc test environment variables. No cached configuration is accepted.
- `composer lint`; `vendor/bin/pint` to format; `composer analyse` (Larastan level 6).
- `php scripts/types.php` regenerates public TS contracts from PHP locale/shell fields and the explicit public-content schema; `php scripts/types.php --check` checks drift.
- `npm run lint`; `npm run typecheck`; `npm test`; `npm run build` (separate public/admin entries plus SSR); `php artisan filament:assets`.
- `npm run test:editor` runs both schema and full installed Filament runtime probes in network-blocked Chromium without listeners. `npm run test:browser` requires published Filament assets, Chromium (`npx playwright install chromium`) and free loopback ports `8765`/`13714`; it builds the guarded browser-assurance fixtures and runs both probes first. Playwright owns/cleans up both processes. Never reuse a server or remove another process to free a port. Browser PHP blocks HTTP except the exact local SSR render/health URLs; ordinary tests block all unfaked HTTP.
- After browser assurance, restore ordinary `npm run build` and run `node tests/browser/production-build.mjs` from this root to verify no fixture chunks/markers remain in production client/SSR artifacts. Never publish browser-assurance builds.
- `composer audit --locked`; `npm audit`; `php scripts/check-secrets.php` (narrow tracked-file pattern check only).
- CI is configured for isolated MySQL 8.4/MariaDB 11.4. Local SQLite success is not proof these services or CI ran.
- `php scripts/test-database-engines.php` is the optional local/CI engine runner. Docker must already run and official images be cached. It uses owned ephemeral containers, random loopback ports, generated environment-only credentials, and a separately executed hostile routine fixture. Never inspect container environment values, mount host data or reuse existing databases.

## Extension conventions and limits
- Staff resources require explicit policies and `strictAuthorization`. No global Administrator `Gate::before` bypass. Persisted middleware rechecks active status, session authorization version and required MFA on Livewire actions.
- All trusted staff changes go through `SaveStaff`; role/active fields are deliberately excluded from mass assignment. Never add MFA-reset convenience tooling. Provisioning is interactive operator-only (`staff:provision`) and seeds remain empty.
- Security-sensitive identity changes increment the session version and rotate remember tokens. Do not add long-lived PHP/Octane support without proving per-request framework/Livewire state reset.
- Shared public props use `ShellProps`; never share unrestricted models, staff identities, settings or credentials. SSR creates a fresh Vue app per render and binds only `127.0.0.1`.
- This is a minimal public shell plus private domain migrations/models and a resumable importer, not a rebuilt homepage. Read README's private importer section before changes. No real imports, SQL restore/parser, public domain routes, checkout or notifications are included; source/business approvals remain blocking where applicable.
- `legacy:import` defaults to a zero-target-write inspection and is disabled by config. Its real source is only a separately approved SELECT-only MySQL/MariaDB clone; there is no CLI array/SQLite test bypass. Never loosen identity/grant/URL/cached-config/HMAC/policy/retention/stale-run gates to get a real import green.
- Only explicit approved UTC is implemented; both SQL sessions pin/verify `+00:00`. Other source/export zones fail closed until reviewed conversion exists. The operational rich-content adapter remains unapproved/unbound; old structural test fixtures are not sanitizers, while the new shared service has its own separately tested safety boundary.
- Domain models still reject mass assignment and serialize to empty arrays. Public content uses the explicit query-issued DTO contracts under `app/Data/PublicContent/`, never model props or arbitrary row/array factories. Do not expose order PII/raw HTML/private import metadata or JS-unsafe BIGINT money. Query-builder import writes never touch staff security.
- Transport is loopback/local or independently approved encrypted tunnel only. Actual server profile gates MySQL 8.4 privilege-only grant parsing versus MariaDB 11.4 metadata-only proof. Never query authentication-bearing grants/user tables on MariaDB or exempt `sys` grants. Unsupported profiles fail closed.
- Source/target metadata must prove InnoDB BASE TABLEs; sessions must stay strict/UTC. Never reconnect/reacquire a lost import session/lock. Preserve historical cents/provenance, staff security and exact committed map/exception coverage.
- `LegacyDatabaseSourceTest` requires the separately provisioned fixed synthetic source schema/principals described in README; it skips SQLite. `TEST_DB_PORT` accepts only digits 1024–65535 while host/schema/user stay fixed and server tests remain CI-only. Do not start engines or reuse local databases to satisfy it.
- Actual synthetic SQL-engine/schema/import/locking/session tests passed locally; GitHub CI itself is unrun. Chromium coverage includes the shell and isolated rich-content fixtures, not a rebuilt public site; read README checkpoints for exact executed scope. Manual AT/zoom/contrast, full accessibility/visual parity, real delivery, protected-source rehearsal and deployment remain unrun gates.

## Shared content milestone boundaries
- Read approved RCM decisions and the frozen transport inventory in the reference `specs/00-scope-and-decisions.md` and `specs/03-architecture.md`; plan `edca6a3f-379a-431a-b9d0-3237bc3b434b`. These are shared primitives, not public routes or production content approval.
- `RichContentService` is the sole structural sanitizer/normalizer. Pass a registered table/column and immutable `ContentPolicy`; unknown/oversized/invalid input fails explicitly. Do not relax Filament's global sanitizer or add an independent browser sanitizer.
- Canonical storage/editor HTML is not public render HTML. Use `rendered->publicValue()` for the exact `{html, policy}` contract; private results/evidence/policy objects deny JSON serialization. `RichContent.vue` owns the public raw-HTML insertion boundary; no runtime templates or browser DOM rewrites.
- Embeds and editor media remain inert. Verified public media requires explicit evidence; legacy MIME/path rows alone are insufficient. Generic public links use `UrlPolicy::publicLink()`, not lower-level `link()`, so encoded storage paths cannot bypass the media boundary.
- `CanonicalRichEditor::forContent()` sanitizes before Tiptap hydration, updates, preview and persistence. New uploads, custom blocks, merge tags and disk/private-URL fallback remain disabled. Use canonical state, never rendered task labels, on save/reopen.
- Query contexts explicitly supply section/type/category/language/UI-locale policy and a UTC clock. Bindings/aliases default empty. No first-match slug lookup, inferred translations, dynamic database-selected components, purchase eligibility or staff/order DTOs.
- Domain IDs, byte counts and cents are decimal strings in public contracts; null and zero remain distinct. Generate TS from the explicit PHP transport schema with `scripts/types.php`; shape validation alone is not rich-content/media authorization.
- `SyntheticImportTransformer` is testing-isolation fenced and unbound. The real command retains `UnapprovedRichContent`; all three import switches, connection approvals and real source/asset/alias manifests remain disabled/unapproved.
