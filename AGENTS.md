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
