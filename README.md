# ASPEKT foundation
A bounded Phase 1 rebuild foundation, not a rebuilt homepage or a production-ready site. Reference specifications are read-only at `/Users/rado/www/valet/aspekt/specs/`; plan `8bac7f95-7038-4b4d-b108-68572762242e`, acceptance FND-001–005. No legacy data, content/catalog/checkout/importer, public accounts, production staff or provider integration is included. O01–O11 still block their dependent work.

## Runtime and locked dependencies
PHP `^8.4` (validated locally on 8.4.28), Node `24.22.3` (`.nvmrc`), Composer 2. Laravel 13, Filament 5, Inertia Laravel/Vue 3, Vue 3, strict TypeScript, Tailwind 4, Vite 8. Exact package versions are in both committed lockfiles. No Boost, API tokens or public authentication scaffold.

## Safe fresh setup
Work only inside this new repository or its isolated worktree. Never copy the reference `.env`, SQL, storage or private data. Installs do not create environment files/keys/databases, migrate or seed. npm lifecycle scripts are disabled by `.npmrc`; Composer runs only package discovery.

1. Run `composer install`, `composer check-platform-reqs` and `npm ci`.
2. For local interactive development only, copy `.env.example` to `.env` **only if it does not already exist**, inspect the blank/local configuration, and run `php artisan key:generate`. This writes the key to the ignored local file; never use `--show`, paste it into logs, or reuse a production key.
3. Explicitly choose a new disposable database. The example uses SQLite; create `database/database.sqlite` only if absent, then run `php artisan migrate` after verifying the selected local target. Never run production imports. The default seeder intentionally creates nothing.
4. Run `php artisan filament:assets` to publish ignored vendor assets. Run `npm run build` for separate public/client, admin-theme and SSR artifacts. Do not serve from the repository root; the webroot is `public/`.
5. Run `php artisan serve --host=127.0.0.1` and, in a separate terminal, `node bootstrap/ssr/ssr.js`. The SSR listener is hard-bound to `127.0.0.1:13714`. `npm run dev` is the alternative client HMR command; the checked production SSR path uses built assets.

The public `/` is an explicitly minimal SK/EN foundation shell. `/language/sk` and `/language/en` preserve the GET session-locale contract (POST also accepted), returning only to `/` while no other public destinations exist. Brand `#A220E8` and the Trebuchet font-family token were source-derived; there is no screenshot/visual-parity claim, copied production imagery, fake content or navigation to unimplemented features.

## Staff operator workflow
Restrict OS/SSH access to application operators: a person able to execute arbitrary application PHP already has privileged access. From an interactive trusted terminal, run `php artisan staff:provision`. It asks for name/email/explicit approved role and a **hidden**, confirmed initial password (minimum 14 characters). There is no password flag, generated-password output, automatic login or MFA reset/bypass command. No real identity is provisioned automatically. The policy-protected `/admin/users` resource also lets an Administrator provision staff and edit role/active state; email changes use the profile's signed verification flow, not arbitrary staff-resource email edits.

All three active staff roles must enroll built-in Filament TOTP and save recovery codes at first login. Secrets use encrypted casts and hidden serialization; Filament hashes recovery codes before their encrypted storage. Recovery codes are single-use. Password reset remains under `/admin/password-reset/*` and does not reset MFA. The profile supports signed email-change verification. All mail is log/array only; the foundation refuses other mailers. Local reset/verification mail logs contain sensitive links and must remain private. Lost authenticator **and** lost recovery codes is an O04 operator-recovery decision, not a reason to bypass MFA.

Permissions fail closed for null-role/inactive users. Administrator: staff/configuration and content/order capability boundaries. Editor: editorial/catalog/media only. Order Manager: orders only. No domain resources are exposed yet. Users have an explicit policy, strict missing-policy enforcement, no delete/bulk-delete actions, self-lockout/last-active-admin protection in a transactional mutation action, safe audit metadata, and role/active/MFA fields outside mass assignment. Security-sensitive role/active/password/email changes invalidate prior session authorization versions and rotate remembered-login tokens. Protected requests and persistent Livewire actions refresh current authorization. Standard request-per-process PHP is supported; Octane/other long-lived PHP workers are not configured or verified.

## Quality commands
Run from the repository root:
- `composer test` (or `vendor/bin/phpunit`); append PHPUnit flags as `composer test -- --filter=StaffSecurityTest`.
- `composer lint`; `vendor/bin/pint` to format; `composer analyse` (Larastan level 6).
- `php scripts/types.php` regenerates TypeScript locale/shell fields from PHP; `php scripts/types.php --check` rejects drift.
- `npm run lint`; `npm run typecheck`; `npm test` (Vitest/Vue Test Utils including concurrent SSR component isolation).
- `npm run build`; or individually `npm run build:client` and `npm run build:ssr`. Public Vue and Filament theme are separate Vite entries, not one shared public bundle. Publish Filament vendor assets with `php artisan filament:assets`.
- `composer audit --locked`; `npm audit`; `php scripts/check-secrets.php` (limited tracked-file key/source-artifact pattern check, not comprehensive independent secret scanning).
- Browser prerequisites: built assets, Filament assets, `npx playwright install chromium`, and **unused** loopback ports 8765/13714. Run `npm run test:browser`. Playwright starts/stops its own PHP/SSR processes and refuses to reuse existing listeners. Never kill an unrelated listener to free these ports.

The formatter dependencies beneath Vue Test Utils have narrowly scoped exact overrides for patched `glob`/`editorconfig`; test the VTU HTML formatter when updating them. Lock changes require both audits plus the full gates above.

## Isolation and evidence
`tests/bootstrap.php` executes before Laravel and `RefreshDatabase`. It forces testing, SQLite memory by default, worktree-local paths, empty DB URLs/socket, safe storage/cache/session/mail/queue and SSR-off; it refuses cached configuration and ignores environment files. HTTP stray requests are blocked and mail/storage are faked. Hostile inherited DB/base/storage/cache paths are regression-tested with nonexistent synthetic sentinels. Server database tests require the explicit CI-only switch and fixed disposable `aspekt_test` database, loopback host and nonprivileged service principal.

Browser smoke uses its own test bootstrap, synthetic key only, SQLite memory, private worktree-local sessions, no `.env` and no staff seed. PHP HTTP egress permits only the exact isolated SSR render/health endpoints with redirects disabled, while Vite hot-mode inheritance is neutralized. Browser requests to third-party origins are blocked. The suite proves real localized initial HTML, two sessions, retained server DOM plus a client-mounted hydration signal, a blocked-JS negative control, and shell/login axe smoke. Locale links currently perform full document navigation, not an Inertia locale transition.

Local evidence: backend unit/feature/security tests, hostile-environment checks, style/static/types/lint/component tests, client/admin/SSR builds, dependency audits and **four Chromium smoke cases** were executed. Tests include native invalid/valid TOTP enrollment/login, one-use recovery login, reset preserving MFA, signed HTTP Livewire positive/negative actions, stale sessions after disable/reactivate and identity changes, fail-closed role/policy rules, and private error responses. The HTTP test helper resets Livewire's per-request runtime caches between requests because Laravel feature tests reuse a container; it does not restamp authorization sessions.

GitHub CI is configured to run those gates and fresh migrations/synthetic identity integrity tests on MySQL 8.4 and MariaDB 11.4. **CI and both service engines have not been executed locally.** WebKit/Firefox, manual keyboard/VoiceOver/NVDA/zoom/contrast, complete staff browser journeys, full visual comparisons, selected-engine concurrency/locking assurance, production provider delivery and deployment are unrun release gates. A passing shell/login axe scan is not a WCAG or full-site parity claim. Publication/catalog/media/import contracts await their approved dependent phases; do not infer unresolved business decisions from this shell.
