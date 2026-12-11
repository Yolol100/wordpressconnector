# PHP coding standards baseline

The repository uses the full official `WordPress` PHP_CodeSniffer ruleset to
inspect all PHP files shipped in `plugin/wordpressconnector`.

The unprivileged `WordPress Coding Standards Audit` workflow uses isolated
audit-only Composer dependencies outside the plugin source:

- WordPress Coding Standards 3.4.1.
- PHP_CodeSniffer 3.13.6.
- No ignored sniff categories, per-file suppressions or narrowed standards.

The audit reports all findings and enforces a **zero-new-findings regression
gate** against the exact protected base with the same pinned tools and ruleset.
A green job does not mean zero existing violations. The summary shows the
error/warning totals; the `wordpress-coding-standards-baseline` artifact contains
the full file/line/sniff report. Do not weaken the gate or hide legacy findings.

New changes should reduce actionable findings, prioritizing security,
internationalization, correct escaping/sanitization and interoperability over
cosmetic whitespace. Record comparable results before and after changes.
Never replace the existing PHP runtime, WordPress, WooCommerce, security or
package tests with this additional regression audit.

Local repeat: install `wp-coding-standards/wpcs:3.4.1` and
`squizlabs/php_codesniffer:3.13.6` using Composer in a separate tool directory,
then run its `vendor/bin/phpcs --standard=phpcs.xml.dist --report=summary`
from the repository root.

### Backward-compatible adapter filenames

The canonical loader uses the lowercase class filenames for Code Snippets and
Filesystem adapters. The original include paths remain as minimal require-once
forwarders so existing direct PHP includes continue to resolve the same classes.
The complete audit still scans these forwarders and reports their legacy casing.
Do not remove them merely to reduce the report count.
