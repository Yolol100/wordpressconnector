# Webactueel MCP — native Docker testplan en bewijs

Status 2026-12-14: **native Docker acceptance for tested scenarios PASS; full release NOT READY**.

## Scope en testomgeving

Eén Cowboy-gebaseerde runtime op de integratiebranch; alleen synthetische gegevens. Geen live WordPress, andere klantwebsites, echte accounts, betalingen of echte SMTP. De Docker-proef is uitgevoerd via Desktop Commander op de bevoegde MSI-computer, met een afzonderlijke interne Docker-network, unieke containers en volumes, geen gepubliceerde poorten en uitsluitend tijdelijke fixtures. De bestaande Docker Engine 29.9.2 is hergebruikt.

- Baseline: d157bf6cb2abec4e3d9f76c626be7f70783f4064, tree ca15600b94db968703c81d4d030da2932ddb7848.
- WordPress 7.1.5 / PHP 8.3.37; bestaande image `wordpress:php8.3-apache`, reported image digest `sha256:5514072bf6fadd563e98959724880fbc0afb99455a8644e878d373aabf7706d5`.
- MariaDB 11.4.14; `mariadb:11.4`, reported image digest `sha256:221c31c85c2243416cd7067326bc803694243bcf1d1edd3e655bee3e3124a476`.
- Official free plugin ZIPs resolved from WordPress.org API; Elementor 4.4.3 (SHA-256 `f4132615ab68a50dcda3f00cbb0bde8b14e4fa70928710765b98bc1a5b0443fb`), WooCommerce 11.3.2 (`fc14c4f29b37ce23074bddd243784dcffdd4f991cfe87c24c2a5ff3278881455`), ACF 6.8.13 (`81a98b039075068324a794350c4272334526e0c2972a6892e89941c13f24bdae`).
- Connector source test fix exact Git blob `3e0db8086bfa7aa5f25d4b10ad2fd6bd64dbd931`.

## Herhaalbaar testplan

| Fase | Oracle/acceptatie | Uitvoering en bewijs |
|---|---|---|
| Source & bootstrap | Exact Git SHA, schoon WordPress + echte MariaDB, native activation | PASS: baseline git archive, WordPress bootstrapped, activation succeeded |
| Syntax & regressie | Alle bestaande PHP-files lint; alle offline fixtures | 80/80 PHP lint; 63/63 assertions on PHP 8.3.37; synthetic registry 90/196 |
| HTTP/MCP | Initialize, tool list, no-store, invalid/missing key, origin, revoke, scoped key, native role/policy | PASS in native-contract.php |
| Core write & herstel | Dry-run/confirmation, exact checksums, stale write rejection, true file write/delete/readback, actual journal and undo, page create/edit/undo | PASS in native-contract.php |
| Providers | Native activation Elementor/WooCommerce/ACF, real tool registry, Elementor metadata read/edit/undo, duplicate IDs, safe mode, widgets/kit read; Gutenberg block edits/undo; product price/stock/undo; ACF fields/undo | 32/32 PASS provider-contract.php, 155 registered tools/handlers |
| Conflicts | 12 pairs of independent concurrent HTTP writes to same file/hash, exactly one verified success each; later external change preserved on conflicting undo | 13/13 PASS concurrency-contract.php, repeated successfully |
| Recovery policy | New native policy must also constrain undo | Baseline 25/26: one reproducible failure; fixed and retested 26/26 PASS |
| Final rerun | Offline plus native/provider/concurrency on corrected files | 63/63 + 26/26 + 32/32 + 13/13 PASS; 71 native scenarios, exit 0 |

The test runner used the actual WordPress database, native API, HTTP endpoint inside Apache, real authorization and journal. The controller ran as www-data. Elementor test initially failed because Safe Mode correctly required confirmation; the test oracle was corrected without disabling the guard. The initial concurrency harness failed to decode SSE; corrected parsing and repeated tests proved exactly one winner in each measured pair. A test-only missing-array-key diagnostic warning was removed. No claim of formal atomicity: a narrow cross-process race and crash between mutation and persistent journal are not ruled out by these finite runs.

## Reproduce the controlled test

1. Use separate Docker project names, an internal network with no published ports, fresh DB/WordPress volumes and no host production mounts. Start the listed official WordPress and MariaDB images using new randomly generated fixture passwords. Create a test WordPress database with WP site title exactly `Webactueel Docker QA` and home host exactly `qa.invalid`, admin user ID 1. Set the HTTP host to qa.invalid in CLI bootstrap. Do not install or run tests against a real site.
2. Extract a git archive of the candidate into `/var/www/html/wp-content/plugins/webactueel-mcp`; activate `webactueel-mcp/cowboy-mcp.php` via native WordPress `activate_plugin()` after including wp-admin/includes/plugin.php, as admin. Enable Apache inside the test container, not externally.
3. In the WordPress container run `php -l` on each PHP file and execute the existing tests/webactueel-*.php offline suite (registry-contract.php with core and all profiles). In a normal repo Python environment use `python3 scripts/check-unified.py`.
4. Run the native suite inside the disposable WordPress container: `docker exec -e WEBACTUEEL_DOCKER_QA=1 -u www-data <test-wordpress-container> php /var/www/html/wp-content/plugins/webactueel-mcp/tests/docker/native-contract.php`. The script exits unless CLI + explicit fixture env + exact site title and hostname; synthetic API keys are created/revoked locally, never printed.
5. Download the pinned official provider ZIPs using the WordPress.org API, verify version and SHA-256 above, validate archive paths, extract into test wp-content/plugins, activate Elementor, WooCommerce, ACF using native activation in separate processes. Then run provider-contract.php and concurrency-contract.php with the same explicit Docker env. If a provider cannot be installed, mark NOT_RUN rather than treating a missing provider as success. Record JSON output, exit code, version and commit.
6. After a reproduced failure fix only the cause, re-run regression, and verify final Git blob. Remove only the dedicated test containers, network, volumes and temp folder; do not prune existing Docker resources.

## Implemented fix

Recovery used a looser path and file policy than writes/deletes. The verified correction uses the shared exact-target/no-symlink/native capability/file-policy checks and existing upload/MU-plugin restrictions. Verifies captured byte length, bounded decoded bytes, same-directory temporary hash, original permissions for existing targets, atomic placement and final hash or verified absence. Cleans its own temporary file in finally. Current WordPress policy remains authoritative. This does not introduce a parallel transport or blanket permissions.

## Performance and open scope

Final concurrent pair median 110.67 ms, maximum 125.15 ms (12 pairs, approximately 200 KB text per request). This is a local Docker fixture timing, not a comparison to the old Connector or a hosted-site SLA. No benchmark baseline, no guaranteed speedup.

Still NOT_RUN: external HTTPS/OAuth browser authorization and actual ChatGPT app discovery; Elementor editor rendering and actual V4 conversion; WooCommerce orders/checkout/payment/HPOS; other real providers (cache purges, SEO, backups, security, form integrations); full PHP and multisite/role matrix; durable pre-mutation journal and crash/fault injection/exclusivity proof; packaging/update/rollback from a release, and acceptance on andrewbaeten.nl. Full unique Royal/GoBuildWP/legacy migration remains incomplete. Do not merge or install on live until relevant gates pass.
