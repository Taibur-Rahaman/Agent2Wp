## What This Is

Agent2Wp exposes a WordPress installation to AI agents through the WordPress Abilities API + MCP Adapter. With PHP execution, filesystem access, and WP-CLI, an agent can do anything WordPress can do — install plugins, modify themes, query the database, call external APIs, build custom functionality on the fly.

Requires WordPress 6.9+. The MCP Adapter is bundled as a Composer dependency (`wordpress/mcp-adapter`, at `vendor/wordpress/mcp-adapter/`).

### Current implementation status

Today there is exactly one permission gate: `agent2wp_permission_callback()` in `includes/helpers.php` checks `agent2wp_is_enabled()` and `agent2wp_current_user_can_manage()` (`manage_options`, or super admin on multisite). Every ability shares it — `execute-php` and `delete-file` are gated identically to `list-posts`.

The safety mechanisms that do exist are narrow and worth preserving: path-traversal confinement (`agent2wp_resolve_path`), the PHP-execution sandbox boundary (`agent2wp_check_php_execution_sandbox`), final-path symlink rejection, domain-change auto-disable (`agent2wp_is_domain_mismatch`), and the production heuristic (`agent2wp_looks_like_production`). They mitigate accidents, not authority. This is why the plugin documents itself as staging/development software.

### Direction

The product is moving toward risk-classified, policy-gated, verified, and audited execution: every action carrying a risk level, high-risk actions requiring approval, mutations verified rather than assumed, and every attempt written to an audit log. Do not treat the current all-or-nothing permission model as a permanent design commitment — when adding an ability, prefer narrow, well-described operations over broad escape hatches, and assume it will need to declare risk and verification metadata later.

The `includes/abilities/gutenberg/` pending-batch queue is the reference implementation of the intended pattern (propose → human finalizes → validate → commit, with base-content hashing and best-effort restore). Reuse its machinery rather than inventing a parallel one.

## Code Quality

All code changes must pass these before committing:

```sh
make mago-format     # auto-format (print-width 120)
make mago-lint       # lint checks
make mago-analyze    # static analysis (PHP 8.0, includes WP stubs)
```

Use the make targets instead of running Mago directly. Ensure no issues or warnings of any kind when you commit. Also fix any previous unrelated issues you find.

**Known pre-existing debt** (as of 2026-08-09 — do not read the rule above as already satisfied): `mago format --check` passes, but `mago lint` reports 35 issues and `mago analyze` reports 21 issues including 10 errors. They are concentrated in `includes/easy-mode.php`, `includes/expert-suite/content-tools.php`, and `includes/expert-suite/specializations.php`. CI (`.github/workflows/ci.yml`) therefore gates on formatting only and runs lint/analyze as non-blocking reports until this is cleared.

NEVER modify release-info.json by hand unless explicitly instructed to do so, that is modified programmatically

Use Bun for JavaScript dependency and script commands in this repository. Do not use npm; for example, use `bun install` and `bun run build`.
