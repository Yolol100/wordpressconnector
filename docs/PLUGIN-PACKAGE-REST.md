# REST plugin package delivery

WordPress Connector supports custom/private plugin ZIP delivery through the existing authenticated HTTPS REST transport.

## Why this is a separate action

`plugin.install` remains the WordPress.org slug installer. `plugin.install_package` handles request-scoped ZIP packages from the private asset store. Private authenticated transport may alternatively supply an HTTPS `source_url`; the Connector downloads it through WordPress safe HTTP into the same private asset store, then applies the identical checksum, archive and plugin-identity checks. Public GitHub runtime never accepts remote URLs.

`plugin.install_package` may use the public GitHub runtime only for a package that is safe to publish. Public mode requires an exact package SHA, exact plugin identity, `network_wide:false`, a boolean activation choice, and a preceding dry-run fingerprint before confirmation. New installs require `overwrite:false`. The only public overwrite exception is the exact plugin identity `webactueel-mailbox-bridge/webactueel-mailbox-bridge.php`; all other public overwrites remain blocked. A ZIP committed to a public request branch is public data, so confidential/custom packages must still use direct authenticated REST or a private repository transport.

## Preconditions

- Use HTTPS and an authenticated WordPress administrator. A dedicated WordPress Application Password is the preferred REST credential.
- Real mutations require the connector write, privileged and system-update gates plus `confirm:true`.
- The WordPress user needs `install_plugins`; overwrite additionally needs `update_plugins`; activation needs `activate_plugins`; network activation needs `manage_network_plugins`.
- PHP `ZipArchive` must be available.
- Upload the verified ZIP under the Connector's trusted request asset root **outside** `wp-content/upgrade/`. WordPress Core clears its upgrade scratch directory before unpacking; the Connector now rejects source ZIPs there rather than losing them during installation.
- Use staging first for a new or unproven package. Package install/overwrite is intentionally non-rollbackable.
- Do not place a confidential package under `assets/inbox/` on a public GitHub branch. Public runtime package installation is only for packages whose bytes may be public.

## Flow

### 1. Upload the exact ZIP

POST multipart form data to:

`/wp-json/webactueel-wordpress-connector/v1/assets`

Fields:

- `request_id`: 8-100 safe characters, for example `plugin-package-20260908-001`;
- `asset_path`: exactly `plugin-packages/<safe-name>.zip`;
- `file`: the ZIP bytes.

Calculate SHA-256 over the exact ZIP bytes before dispatch and keep the lowercase 64-character checksum.

### 2. Dry-run the package

POST JSON to:

`/wp-json/webactueel-wordpress-connector/v1/execute`

```json
{
  "request_id": "plugin-package-20260908-001",
  "action": "plugin.install_package",
  "payload": {
    "source_path": "plugin-packages/acme-tools.zip",
    "sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
    "expected_plugin": "acme-tools/acme-tools.php",
    "overwrite": false,
    "activate": true,
    "network_wide": false
  },
  "dry_run": true,
  "confirm": false
}
```

A successful dry-run verifies the stored bytes, archive structure and target state and returns `current_state_token` for stale-state protection.

Important: REST execute cleanup is fail-closed. A dry-run consumes and removes that request's uploaded assets. Re-upload the exact same ZIP with the same `request_id` and `asset_path` before the real execution. The SHA-256 must still match.

### 3. Re-upload, then confirm

After re-uploading the exact package, repeat the execute request with `dry_run:false`, `confirm:true` and pass the dry-run token as `expected_state_token`:

```json
{
  "request_id": "plugin-package-20260908-001",
  "action": "plugin.install_package",
  "payload": {
    "source_path": "plugin-packages/acme-tools.zip",
    "sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
    "expected_plugin": "acme-tools/acme-tools.php",
    "overwrite": false,
    "activate": true,
    "network_wide": false
  },
  "dry_run": false,
  "confirm": true,
  "expected_state_token": "replace-with-current_state_token-from-dry-run"
}
```

The confirmed execute call also cleans its request assets after the attempt. If a retry is needed, upload the package again.

## Public GitHub runtime

For a public repository request branch, the package bytes and request JSON are public. The guarded public route permits new installs with `overwrite:false` and `network_wide:false`. It also permits `overwrite:true` only when `expected_plugin` is exactly `webactueel-mailbox-bridge/webactueel-mailbox-bridge.php`; this narrow exception exists to update the already-public Mailbox Bridge without making generic public plugin replacement possible. SHA-256, archive structure, plugin identity, WordPress capabilities, stale-state fingerprint and activation readback remain mandatory.

The public dry-run writes only a sanitized receipt to GitHub. Use its `before_fingerprint` as `expected_fingerprint` on the confirmed request. Public requests may not publish `expected_state_token`. Because REST execution cleans request assets after each attempt, re-upload the exact ZIP on the confirmed request branch revision.


## Optional private HTTPS ZIP URL

A private authenticated request may use `source_url` instead of `source_path` for either `plugin.install_package` or `theme.install_package`. Configure `WPCONNECTOR_ALLOW_REMOTE_PACKAGE_URLS=1` explicitly on the WordPress server. This option is disabled by default and is never enabled by Connector auto-configuration.

- The URL must be HTTPS, public-routable, contain no embedded credentials, use the default HTTPS port and have no fragment.
- WordPress `wp_http_validate_url` and `wp_safe_remote_get` enforce safe destinations and redirects. The download is limited to 20 MiB, three redirects and 45 seconds.
- The request must still supply the exact SHA-256 and exact expected plugin file or theme stylesheet. Archive structure and identity validation are unchanged.
- The downloaded ZIP is staged in the trusted request asset store and removed after the attempt. The public GitHub validator rejects `source_url`; public mode continues to require uploaded, public ZIP bytes.
- The sanitized result reports only the source host, never the full URL or its query string.

## Install versus overwrite

- New plugin: use `overwrite:false`. The exact plugin must not already be installed and its destination directory must not already exist.
- Existing custom/private plugin replacement: use `overwrite:true`. `expected_plugin` must already be installed and the caller must have `update_plugins`.
- `activate:true, network_wide:false` performs **normal**, non-silent activation, including WordPress `register_activation_hook()` callbacks when the plugin was previously inactive. An already-active plugin is not reactivated during a package overwrite. Require permission checks and verify activation state afterward.
- `activate:true, network_wide:true` ensures network activation on multisite, even if the plugin was already active only on the current site.
- WordPress Connector itself cannot be replaced through this generic action. Connector self-update uses the dedicated `connector.update.check` / `connector.update.apply` path pinned to canonical `Yolol100/wordpressconnector` releases.

## Package validation

Before WordPress `Plugin_Upgrader` receives the ZIP, the connector verifies:

- exact `plugin-packages/<safe-name>.zip` request path and request-scoped asset-root containment;
- `.zip` extension and maximum compressed package size;
- caller-supplied SHA-256 against the stored bytes;
- bounded entry count and bounded total uncompressed bytes;
- no absolute paths, Windows drive paths, traversal segments, backslash paths, NUL/control characters, duplicate archive paths or symlink entries;
- exactly one top-level plugin directory;
- exactly one detectable main plugin file directly inside that directory with a `Plugin Name` header;
- exact equality between that detected main plugin file and `expected_plugin`;
- no ambiguous overwrite or destination-directory collision;
- exact installed-plugin identity readback after WordPress finishes.

Nested PHP files are not treated as candidate main-plugin headers. This avoids rejecting legitimate packages that contain examples, tests or libraries with plugin-like comments below the top-level plugin directory.

## Limits

Default package limit: 20 MiB compressed. `WPCONNECTOR_MAX_PLUGIN_PACKAGE_BYTES` may lower that limit but is capped at 20 MiB. ZIP inspection caps archive entries at 2,500 and total uncompressed data at 100 MiB.


## Guarded theme ZIP delivery (private authenticated transport only)

`theme.install_package` installs a new theme ZIP using the existing
Connector asset store and WordPress Core `Theme_Upgrader`. The registered
action is available over public GitHub OIDC **only for new installs** with `overwrite:false`, a published ZIP, a dry-run fingerprint, exact checksums and explicit confirmation. Private source ZIPs must not be uploaded to public branches.

- Upload `theme-packages/<safe-name>.zip` under the same private request asset
  root; provide exact lowercase SHA-256, exact `expected_stylesheet` and
  explicit boolean `overwrite`.
- The ZIP must have exactly one root directory matching that stylesheet and
  contain `style.css` with a WordPress `Theme Name:` header.
- The inspector rejects traversal, symlinks, duplicate archive entries, bad
  paths, ZIP bombs beyond existing limits and wrong theme identity.
- Requires an independently paired WordPress administrator, `install_themes`,
  guarded system updates, `confirm:true`, and a dry-run/stale-state check.
- New theme installation uses `overwrite:false`. It does not activate or
  switch the current theme.
- Public runtime forbids `overwrite:true` completely. With private direct REST, existing-theme `overwrite:true` currently supports **dry-run only**:
  confirmed replacement is supported only for inactive, standalone themes
  under an explicit server-side `WPCONNECTOR_ALLOW_THEME_PACKAGE_REPLACE=1`
  operator gate after staging restoration has been verified. WordPress Core
  moves the previous theme to a temporary backup before installing; failure
  triggers a restoration attempt with a SHA-256 readback of the original
  style.css. On success the temporary backup is deleted and its cleanup state
  is returned. There is still NO durable post-success rollback: require a
  tested independent site backup before running this against production. Active themes, their parent and parent themes
  used by installed children are protected.
- Theme deletion and existing-file edits are already registered separately
  as `theme.delete` and `filesystem.write_text`, but are private-only;
  deletion is non-rollbackable and must never be performed without a verified
  backup, authorization, and an explicit target.
- WordPress Core's theme ZIP installer supports `overwrite_package` in
  principle. The Connector intentionally does not enable it automatically
  until rollback is independently proven.

This change neither grants administrator permissions nor updates installed
sites. It must be released and installed with staging verification first.
