# Webactueel MCP — unified successor (development only)

Decision 2026-12-14: use one Cowboy MCP runtime and its existing tool registry, not four concurrently installed plugins. Port useful free-source capabilities from Royal MCP, GoBuildWP and the legacy Webactueel connector. Preserve upstream copyright, GPL notices and attribution. Do not import proprietary Pro code, license-bypass code, or vendor cloud integrations automatically.

## Source provenance

| Source | Pinned commit | Use |
|---|---|---|
| [Cowboy MCP](https://github.com/februality/cowboy-mcp/tree/87c9370ab748a8b6d238889cdc72bddf334f671f) | 87c9370ab748a8b6d238889cdc72bddf334f671f | 1.7.10; full upstream tree of 115 files initially copied byte-identically; tree a78fb1f3d95834e5992e9be8d7abe6e4c24b3590; GPL-2.0-or-later |
| [Royal MCP](https://github.com/royalplugins/royal-mcp/tree/938cc157a18792063359c27c646e2691443d6b44) | 938cc157a18792063359c27c646e2691443d6b44 | free GPL provider capability predicates; six extra cache providers |
| [GoBuildWP](https://github.com/gobuildwp/wordpress-mcp-ai-gobuildwp/tree/1cd77f670ee88a2176c97097537d646bd9a214ee) | 1cd77f670ee88a2176c97097537d646bd9a214ee | free GPL helpers adapted for atomic element mapping and design contrast; upstream notices retained |
| [Legacy WordPress Connector](https://github.com/Yolol100/wordpressconnector/tree/archive/wordpressconnector-candidate-20261214) | 65d695d3b87929852c18ced591648c052f706ebf | existing source preserved on archive branch; checksum-based file guards and readback concepts |

The old main branch and candidate PR remain unchanged. This is a source archive branch, not repository-level GitHub archival or removal of the installed plugin. No live website, credential, consent, grant or service has been modified.

## Implemented in the successor

- Royal: detect nine cache-provider APIs via the existing Cowboy registry, six additional providers; detection does not prove purging or configuration.
- GoBuildWP: bounded Elementor classic/Atomic structure audit, duplicate-ID validation before template writes, solid-colour contrast calculation. No full V4 converter, layout builder, rendered accessibility audit or provider write acceptance yet.
- Legacy: exact SHA-256 required for an existing file overwrite; native permission/policy checks; deny secret and own-plugin writes; no implicit parent-directory creation; temporary write, permission preservation and independent readback. Existing Cowboy journal capture must match the before image; missing capture is refused, missing journal commit or failed readback is not reported as verified success. Cross-process locking, persistent pre-write backup, crash recovery, large files beyond the existing read limits and real rollback persistence still require verification.
- Safety/identity: local opt-in for Cowboy Hub connections; development candidate name and distinct Update URI. Existing vendor features are not claimed removed, and no updater or live integration is accepted.

## Executed isolated checks

Run the following individually with PHP 8+ in a disposable environment. WordPress/provider APIs and the journal in these fixtures are simulated. These are not a real WordPress integration suite.

- php tests/webactueel-cache-inventory.php — 5/5
- php tests/webactueel-elementor-contract.php — 12/12
- php tests/webactueel-file-guard.php — 16/16
- php tests/webactueel-dispatch-contract.php — 7/7; real dispatcher, simulated journal
- php tests/webactueel-hub-opt-in.php — 6/6

Total: 46 passing targeted checks, plus PHP lint on changed PHP files. No site installation or end-to-end WordPress/provider/OAuth test.

## Remaining implementation and acceptance

1. Inventory and deduplicate remaining free Royal provider integrations: forms, Divi/builders, SEO, ACF, WooCommerce, backup, security, redirects and others. Port only meaningful missing operations, with native role/target validation and proper scope/undo metadata.
2. GoBuildWP: granular Elementor V3/V4 operations, containers, responsive controls, global styles, dynamic tags, templates, Gutenberg and design tokens/quality tools. Verify provider versions and actual write/readback, not just registration.
3. Legacy: review exact-file access and recovery, authorization/replay/isolation safeguards and updater/release verification. Do not duplicate or automatically activate the previous central service; use the existing Cowboy transport wherever suitable.
4. Review upstream privilege defaults, credential fallback, Power Mode, CLI/database tools, filesystem boundaries, concurrent writes, third-party services and dependencies. No unrestricted credentials or new provider access.
5. Test in an isolated real WordPress environment with required providers. Validate direct ChatGPT compatibility/authorization, least privilege, confirmed changes, audit, durable backup and recovery. Build a reproducible verified ZIP with a safe fork update path. Do not install a development branch.
6. Only after these pass, and with site-specific consent and recovery readiness, install and test on andrewbaeten.nl. Retire the old connector only after the new route is proven and rollback remains available. Do not modify other websites.

Status: development baseline + first integrated capabilities; full migration and live acceptance incomplete.
