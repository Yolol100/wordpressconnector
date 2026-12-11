# Elementorconnector -> wordpressconnector migration

## Status

Source consolidation was completed in WordPress Connector 1.9.0; bulk export parity requires 1.9.1+. This is source history, not proof that every site has migrated.

- `Yolol100/wordpressconnector`: live WordPress/Elementor read/write/rollback bridge.
- `Yolol100/elementorjson`: separate JSON validation, disposable import/roundtrip/render/browser evidence; retain.
- `Yolol100/Elementorconnector`: legacy-only, no new product capability.

## Canonical route

`ChatGPT / WP Agent -> WordPress Connector REST -> WordPress/Elementor -> exact readback + rollback`

The old Elementorconnector request/result workflows were retired. **Current WordPress Connector** still uses `.github/workflows/wordpress-request.yml` and `.github/workflows/wordpress-zero-config-execute.yml` as an active, security-tested authenticated GitHub OIDC transport, separate from direct REST/MCP. Retain both workflows.

## Parity retained in WordPress Connector

- Elementor document inspect/create/replace/patch through Elementor APIs;
- Elementor Core/Pro/add-on capability inventory;
- Elementor V3/V4 forms;
- WordPress content, Gutenberg, ACF, WooCommerce, Yoast and media adapters;
- mutation lock, idempotency and rollback snapshots;
- `expected_fingerprint` plus site-scoped HMAC `expected_state_token` stale-state guards;
- Page/Post Elementor JSON export;
- admin Page/Post/Saved Template JSON import with explicit replace or create-new-draft flow;
- Saved Template native export fallback;
- optional Page/Post export bundle containing the matching Theme Builder header/footer;
- bulk Elementor JSON ZIP export for Pages, Posts, and Saved Templates with `manifest.json` and bounded limits (removal-gate parity in 1.9.1+).

## Runtime removal checklist

Before retiring the legacy repository/plugin, require WordPress Connector 1.9.1+ on every previously connected site and verify on staging:

- `connector.discover`, `system.doctor`, `elementor.capabilities`;
- Elementor inspect/create/replace with exact readback;
- stale fingerprint/token rejection before write;
- idempotent repeated request behavior;
- forced-failure rollback;
- Page/Post JSON create + replace;
- Saved Template import/export;
- bulk JSON ZIP export and `manifest.json` with bounded limits;
- Theme Builder site-parts export when Elementor Pro is present;
- representative ACF/WooCommerce/Yoast/media reads and required writes.

Before repository removal, require that no active site still has the legacy Elementor JSON Bridge enabled and no active Skill, controller callsite or CI workflow requires the legacy repository. Record owner and Website QA acceptance, rollback evidence and explicit approval for any site deactivation or repository removal/archive. Until those gates pass, preserve the legacy fallback. Do not remove `Yolol100/elementorjson`.
