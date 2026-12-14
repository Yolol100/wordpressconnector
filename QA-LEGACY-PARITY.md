# Legacy action parity — source inventory (not release approval)

Legacy source: `991cf64024eb75c9bc0a9760869424a7055a2d49`, [219-action catalog](https://github.com/Yolol100/wordpressconnector/blob/991cf64024eb75c9bc0a9760869424a7055a2d49/docs/ACTION-CATALOG.md). Candidate source: `2793641989296f1bdf72f4cdb60b4ecb78728320`, tool definitions under `includes/tools/`. This maps every catalog action once; static matching is not runtime equivalence. Dynamic native abilities depend on installed providers and are not counted as proven. No arbitrary CLI, SQL, generic option, or PHP execution is accepted as a replacement.

| Status | Count | Meaning |
|---|---:|---|
| R | 64 | Related direct tool; verify exact contract and existing evidence before acceptance |
| P | 57 | Partial/different scope, permission, projection or recovery |
| G | 79 | Dedicated route not identified; missing or deliberately excluded pending scoped decision |
| I | 19 | Legacy internal restore/retention or recovery-linked action; preserve recovery semantics, not necessarily expose one-for-one |

**Total: 219/219 mapped; 0 automatically marked fully equivalent.** Prior native tests are reusable proof of their exact exercised scenarios, not all legacy contracts.

| Legacy action | Status | Candidate route | Remaining difference / acceptance requirement |
|---|---|---|---|
| `acf.delete` | R | wp_acf_delete_field | Value deletion route; target types and schema permissions must be compared. |
| `acf.field_groups` | R | wp_acf_get_field_groups; wp_acf_get_field_group_fields | Native ACF inventory; compare field coverage and role policy. |
| `acf.get` | R | wp_acf_get_field; wp_acf_get_fields | Native ACF read; post, user, term and options scope needs exact testing. |
| `acf.portfolio_stats_update` | P | wp_acf_update_field | Dedicated eight-field, atomic guarded contract missing. |
| `acf.schema.ensure_text_fields` | G | — | No dedicated schema creation route found; field value writes are not schema creation. |
| `acf.schema.remove_text_fields` | I | — | Legacy rollback/owned-schema deletion; must travel with a verified schema creation contract. |
| `acf.schema.ensure_fields` | G | — | No dedicated schema creation route found; field value writes are not schema creation. |
| `acf.schema.remove_fields` | I | — | Legacy rollback/owned-schema deletion; must travel with a verified schema creation contract. |
| `acf.schema.create_field_group` | G | — | No dedicated schema creation route found; field value writes are not schema creation. |
| `acf.schema.delete_field_group` | I | — | Legacy rollback/owned-schema deletion; must travel with a verified schema creation contract. |
| `acf.update` | R | wp_acf_update_field | Native value update and undo proven for a fixture; not all target types. |
| `auto_image_attributes.inspect` | G | — | Provider-specific upload/bulk settings absent; generic media metadata is not equivalent. |
| `auto_image_attributes.update` | G | — | Provider-specific upload/bulk settings absent; generic media metadata is not equivalent. |
| `cache.flush` | P | wp_cache_flush | Native object-cache scope only in no-provider mode; never silently switch to a page cache purge. |
| `comment.get` | P | wp_list_comments | List route is not exact single-comment permission/projection. |
| `comment.list` | R | wp_list_comments | Compare privacy, filters and pagination. |
| `comment.trash` | P | wp_delete_comment | Deletion versus trash/restore policy must be tested. |
| `comment.update` | R | wp_update_comment | Compare editable fields and permission. |
| `code_snippets.catalog_only.inspect` | G | — | No dedicated bounded snippet/preset operation. Do not substitute arbitrary PHP or CLI. |
| `code_snippets.catalog_only.ensure` | G | — | No dedicated bounded snippet/preset operation. Do not substitute arbitrary PHP or CLI. |
| `code_snippets.catalog_only.undo` | I | — | Requires exact native preset/patch rollback contract. |
| `code_snippets.patch` | G | — | No dedicated bounded snippet/preset operation. Do not substitute arbitrary PHP or CLI. |
| `code_snippets.restore_code` | I | — | Requires exact native preset/patch rollback contract. |
| `connector.actions` | R | cowboy_discover | Catalog route; not legacy transport or action IDs. |
| `connector.batch` | P | wp_batch_execute | Sequential and continues on error; legacy compensation guarantee missing. |
| `connector.read_batch` | P | wp_read_batch | Native 1–25 published page/post reads proven; other allowed legacy leaves missing. |
| `connector.setup.inspect` | P | wp_get_mcp_settings; wp_connection_doctor | No exact private readiness projection for OAuth/backup/staging. |
| `connector.rest_catalog` | P | wp_get_rest_routes | Route inventory; compare sanitized method projection and caps. |
| `connector.cleanup` | I | — | Legacy request/rollback retention internal action; candidate journal retention is separate, no direct port. |
| `connector.mutation_status` | P | cowboy_mcp_get_audit_log; wp_list_changes | No exact request-ID outcome, pending lock and rollback snapshot status contract. |
| `connector.discover` | P | cowboy_discover; wp_site_info | Different catalog and site/provider projection. |
| `connector.update.check` | G | — | Published canonical release verification/update path not proven for candidate; do not self-update via arbitrary tools. |
| `connector.update.apply` | G | — | Published canonical release verification/update path not proven for candidate; do not self-update via arbitrary tools. |
| `connector.rollback` | P | wp_undo_change | Native journal undo proven; legacy request_id/old snapshots are not migrated. |
| `core.check_updates` | G | — | Dedicated version-aware core update contract not found; CLI is not parity. |
| `core.update` | G | — | Dedicated version-aware core update contract not found; CLI is not parity. |
| `custom_css.inspect` | G | — | Additional CSS is Core custom_css post/API; theme file operations and global styles are not equivalent. |
| `custom_css.update` | G | — | Additional CSS is Core custom_css post/API; theme file operations and global styles are not equivalent. |
| `custom_css.patch` | G | — | Additional CSS is Core custom_css post/API; theme file operations and global styles are not equivalent. |
| `cron.delete` | G | — | Dedicated bounded hook-specific cron operations not found. |
| `cron.list` | G | — | Dedicated bounded hook-specific cron operations not found. |
| `cron.run` | G | — | Dedicated bounded hook-specific cron operations not found. |
| `cron.schedule` | G | — | Dedicated bounded hook-specific cron operations not found. |
| `elementor.capabilities` | P | wp_elementor_list_widgets; wp_elementor_get_widget_schema; wp_elementor_get_atomic_style_schema | Different capability projection; native Pro coverage not proven. |
| `elementor.create_document` | G | — | No dedicated creation with document-type validation and rollback. |
| `elementor.form_capabilities` | G | — | Elementor Pro forms require separate native provider contract; generic forms inventory is not equivalent. |
| `elementor.form_inspect` | G | — | Elementor Pro forms require separate native provider contract; generic forms inventory is not equivalent. |
| `elementor.form_upsert` | G | — | Elementor Pro forms require separate native provider contract; generic forms inventory is not equivalent. |
| `elementor.header_links.inspect` | G | — | No exact guarded header links operation. |
| `elementor.header_links.replace` | G | — | No exact guarded header links operation. |
| `elementor.inspect` | P | wp_elementor_get_page_content; wp_elementor_get_template | Native read route; inspect document type/schema scope. |
| `elementor.inventory` | P | wp_elementor_list_templates; wp_elementor_list_widgets | Partial inventory; compare exact template/page/provider scope. |
| `elementor.patch_element` | P | wp_elementor_update_template | Template whole document update is not an atomic exact element patch contract. |
| `elementor.regenerate` | G | — | No dedicated native Elementor cache/CSS generation action identified. |
| `elementor.replace_document` | P | wp_elementor_update_template | Native library template update/undo proven; arbitrary page document and Pro scope not proven. |
| `filesystem.create_text` | P | wp_write_file | Create path and overwrite semantics differ; exact new-only contract not independently proven. |
| `filesystem.delete_text` | R | wp_delete_file | Native SHA and rollback verified in sandbox; compare paths and legacy request identity. |
| `filesystem.inspect` | P | wp_read_file | File read includes metadata/hash, but different bounds and secret policy. |
| `filesystem.list` | R | wp_list_directory | Compare target root and listing limits. |
| `filesystem.read_text` | R | wp_read_file | Native text read, SHA and redaction; compare old root and size policy. |
| `filesystem.write_text` | R | wp_write_file | Native write/undo and conflicts tested; compare legacy paths and idempotency. |
| `gutenberg.inspect` | R | wp_list_blocks | Native block read tested; compare schema and selectors. |
| `gutenberg.patch` | P | wp_edit_blocks | Native block write/undo tested; exact old operation/schema and replacement semantics not proven. |
| `gutenberg.replace` | P | wp_edit_blocks | Native block write/undo tested; exact old operation/schema and replacement semantics not proven. |
| `media.assign` | P | wp_update_post; wp_woo_update_product | Some featured/media paths may overlap; site icon/logo/gallery contract not proven. |
| `media.get` | P | wp_get_post; wp_list_media | No dedicated exact attachment metadata projection. |
| `media.import` | R | wp_upload_media | Upload route; source and import protection differ. |
| `media.list` | R | wp_list_media | Compare filters and response fields. |
| `media.regenerate` | R | wp_regenerate_thumbnails | Verify exact target, generated files and undo. |
| `media.rename` | G | — | Metadata update is not physical filename rename/reference preservation. |
| `media.update` | R | wp_update_media | Compare editable fields and guarded readback. |
| `maintenance.cache_capabilities` | P | wp_cache_get_inventory; wp_cache_get_provider; wp_cache_get_settings | W3TC proven; Elementor/Asset CleanUp cache route and exact provider evidence differ. |
| `maintenance.cache_flush` | P | wp_cache_flush | Provider scope/confirmation differs; real W3TC proven, LiteSpeed pending, WP Rocket package absent. |
| `menu.create` | R | wp_create_menu | Native classic menu route; verify assignment and ID preservation. |
| `menu.delete` | R | wp_delete_menu | Compare deletion and restoration semantics. |
| `menu.get` | P | wp_list_menu_items; wp_list_menus | Exact menu projection may differ. |
| `menu.item_upsert` | P | wp_set_menu_items | Replaces all menu items and changes IDs; NOT a safe exact item upsert substitute. |
| `menu.list` | R | wp_list_menus | Compare menu, location and item fields. |
| `menu.location_set` | P | wp_update_menu | Replaces menu's location assignments; exact single-location contract differs. |
| `menu.update` | R | wp_update_menu | Compare update fields and rollback. |
| `meta.delete` | G | — | Generic exact metadata deletion across post/term/user/comment absent. |
| `meta.get` | P | wp_get_post | Post metadata only; no exact multi-object native route. |
| `meta.update` | P | wp_update_post | Post meta subset; term/user/comment and exact guards not demonstrated. |
| `multisite.site.create` | G | — | Multisite/network contracts missing; no fallback through CLI. |
| `multisite.site.delete` | G | — | Multisite/network contracts missing; no fallback through CLI. |
| `multisite.site.list` | G | — | Multisite/network contracts missing; no fallback through CLI. |
| `multisite.site.update` | G | — | Multisite/network contracts missing; no fallback through CLI. |
| `network_option.delete` | G | — | Multisite/network contracts missing; no fallback through CLI. |
| `network_option.get` | G | — | Multisite/network contracts missing; no fallback through CLI. |
| `network_option.update` | G | — | Multisite/network contracts missing; no fallback through CLI. |
| `option.delete` | G | — | No dedicated generic read/delete; preserve sensitive option restrictions. |
| `option.get` | G | — | No dedicated generic read/delete; preserve sensitive option restrictions. |
| `option.update` | P | wp_update_option | Candidate protected keys and guard differ; do not use for provider-owned settings or protected identities. |
| `plugin.activate` | R | wp_activate_plugin | Compare target identity and rollback. |
| `plugin.directory.search` | G | — | No dedicated WordPress.org search route identified. |
| `plugin.deactivate` | R | wp_deactivate_plugin | Compare exact plugin identity and self-protection. |
| `plugin.delete` | R | wp_delete_plugin | Compare protected package and rollback semantics. |
| `plugin.install` | R | wp_install_plugin | Directory install path; compare source and confirmation. |
| `plugin.install_package` | G | — | Exact checksum ZIP install action missing; test-only installer not a callable equivalent. |
| `plugin.list` | R | wp_list_plugins | Compare network/multisite and available update metadata. |
| `gtranslate.settings.inspect` | G | — | Dedicated version-bound language adapter missing. |
| `gtranslate.settings.update` | G | — | Dedicated version-bound language adapter missing. |
| `gtranslate.settings.restore` | I | — | Legacy guarded restore tied to missing language adapter. |
| `optimizer.settings.inspect` | G | — | EWWW/Asset CleanUp bounded provider settings absent. |
| `optimizer.settings.update` | G | — | EWWW/Asset CleanUp bounded provider settings absent. |
| `optimizer.settings.restore` | I | — | Requires original provider snapshot and verified mutation. |
| `plugin.audit.inspect` | P | wp_list_plugins; wp_site_health | No exact privacy-preserving plugin audit contract. |
| `plugin.settings.catalog` | G | — | Native provider-specific profile catalog/settings not equivalent to arbitrary options. |
| `plugin.settings.inspect` | G | — | Native provider-specific profile catalog/settings not equivalent to arbitrary options. |
| `plugin.settings.update` | G | — | Native provider-specific profile catalog/settings not equivalent to arbitrary options. |
| `plugin.update` | R | wp_update_plugin | Candidate self-update blocked; compare package backup and vendor scope. |
| `portfolio.case_text_update` | P | wp_update_post; wp_acf_update_field | No dedicated exact three-field editorial guard and atomic rollback. |
| `post.draft_title.read` | G | — | Exact native staging bearer and one-target consent contract not replaced. |
| `post.draft_title.prepare` | G | — | Exact native staging bearer and one-target consent contract not replaced. |
| `post.draft_title.apply` | G | — | Exact native staging bearer and one-target consent contract not replaced. |
| `post.create` | R | wp_create_post | Native draft creation verified; compare full field set and status rights. |
| `post.get` | R | wp_get_post | Matched public page reads proven; private/draft and field projection differ. |
| `post.list` | R | wp_list_posts | Matched date list and fixed ID sorting proven; full filter parity unproven. |
| `post.restore` | P | wp_update_post | Setting status is not exact restore of previous trash state. |
| `post.restore_revision` | R | wp_restore_revision | Compare exact revision ownership, verification and rollback. |
| `post.revisions` | R | wp_list_revisions | Compare response shape and permissions. |
| `post.trash` | P | wp_delete_post | Confirm trash-only behavior vs forced deletion and undo. |
| `post.update` | R | wp_update_post | Native update and undo proven; exact stale-state and field contract not identical. |
| `post.literal_replace` | G | — | Bulk search/replace is not exact one-page literal patch with fingerprint. |
| `site_editor.global_styles.inspect` | P | wp_get_global_styles | Native global styles route; compare Core REST capabilities and active theme. |
| `site_editor.template.inspect` | R | wp_get_template | Template retrieval; compare active-theme target and fingerprint. |
| `site_editor.template.list` | R | wp_list_templates | Compare template/part filters and scope. |
| `site_editor.template.restore` | I | wp_undo_change; wp_reset_template | Reset and journal undo are not exact legacy snapshot restore; pair with validated update. |
| `site_editor.template.update` | P | wp_save_template | Different template mutation and consent/fingerprint contract. |
| `site.identity.inspect` | P | wp_site_info | No exact four-field projection with the legacy permissions. |
| `site.identity.update` | P | wp_update_option | No dedicated fingerprint/locale validation/atomic four-field write. Do not substitute generic options blindly. |
| `site.identity.restore` | I | — | Requires exact legacy snapshot or new verified identity undo. |
| `rewrite.flush` | G | — | Read-only rewrite rule listing is not regeneration. |
| `role.create` | G | — | Dedicated role contracts absent; do not modify permissions through generic options. |
| `role.delete` | G | — | Dedicated role contracts absent; do not modify permissions through generic options. |
| `role.list` | G | — | Dedicated role contracts absent; do not modify permissions through generic options. |
| `role.update` | G | — | Dedicated role contracts absent; do not modify permissions through generic options. |
| `system.doctor` | P | wp_connection_doctor; wp_site_health | Different diagnostic projection. |
| `term.assign` | P | wp_create_post; wp_update_post | Category/tag subset, not exact arbitrary taxonomy and explicit empty-array contract. |
| `term.create` | R | wp_create_term | Compare native object types and guard. |
| `term.delete` | R | wp_delete_term | Compare exact scope and rollback. |
| `term.get` | P | wp_list_terms | No dedicated exact term lookup. |
| `term.list` | R | wp_list_terms | Compare filters and pagination. |
| `term.update` | R | wp_update_term | Compare allowed fields and stale-state behavior. |
| `theme.delete` | R | wp_delete_theme | Compare exact identity and protection. |
| `theme.install` | R | wp_install_theme | Repository install; compare vendor validation. |
| `theme.install_package` | G | — | Exact checksum ZIP install path missing. |
| `theme.list` | R | wp_list_themes | Compare update/child-theme info. |
| `theme.switch` | R | wp_switch_theme | Compare installed-theme verification and undo. |
| `theme.update` | R | wp_update_theme | Compare package verification and restore. |
| `theme_mod.get` | G | — | Dedicated theme mod access absent. |
| `theme_mod.remove` | G | — | Dedicated theme mod access absent. |
| `theme_mod.update` | G | — | Dedicated theme mod access absent. |
| `user.create` | R | wp_create_user | Compare role, credentials and consent boundaries. |
| `user.delete` | R | wp_delete_user | Compare reassign/force safeguards. |
| `user.get` | R | wp_get_user | Compare private fields/redaction and role. |
| `user.list` | R | wp_list_users | Compare private fields/redaction and pagination. |
| `user.update` | R | wp_update_user | Compare credential and role changes; never expand privileges automatically. |
| `user.force_password_reset` | G | — | Dedicated credential-reset contract not identified; no substitute. |
| `woocommerce.attribute.create` | G | — | Global attribute CRUD not identified; product attributes are not equivalent. |
| `woocommerce.attribute.delete` | G | — | Global attribute CRUD not identified; product attributes are not equivalent. |
| `woocommerce.attribute.list` | G | — | Global attribute CRUD not identified; product attributes are not equivalent. |
| `woocommerce.attribute.update` | G | — | Global attribute CRUD not identified; product attributes are not equivalent. |
| `woocommerce.customer.get` | R | wp_woo_get_customer | Compare sensitive fields and role policy. |
| `woocommerce.order.get` | R | wp_woo_get_order | Native HPOS read verified; compare private data scope. |
| `woocommerce.order.list` | R | wp_woo_list_orders | Compare filters and sensitive fields. |
| `woocommerce.shipping_zone.get` | P | wp_woo_list_shipping_zones | No exact dedicated zone read. |
| `woocommerce.shipping_zone.list` | R | wp_woo_list_shipping_zones | Compare method and region fields. |
| `woocommerce.tax_class.list` | G | — | Tax rate list not tax class enumeration. |
| `woocommerce.tax_rate.list` | R | wp_woo_get_tax_rates | Compare tax classes and pagination. |
| `woocommerce.coupon.create` | R | wp_woo_create_coupon | Compare exact field and provider validation. |
| `woocommerce.coupon.get` | R | wp_woo_get_coupon | Compare sensitive fields. |
| `woocommerce.coupon.list` | R | wp_woo_list_coupons | Compare filters. |
| `woocommerce.coupon.update` | R | wp_woo_update_coupon | Compare field and rollback contract. |
| `woocommerce.product.create` | R | wp_woo_create_product | Native create and undo tested; compare product types. |
| `woocommerce.product.get` | R | wp_woo_get_product | Native read verified; compare fields. |
| `woocommerce.fulfillment.locations.inspect` | G | — | No exact fulfillment provider/locations contract; not order CRUD. |
| `woocommerce.fulfillment.locations.update` | G | — | No exact fulfillment provider/locations contract; not order CRUD. |
| `woocommerce.fulfillment.locations.restore` | I | — | Restore only alongside exact original fulfillment operation. |
| `woocommerce.fulfillment.create` | G | — | No exact fulfillment provider/locations contract; not order CRUD. |
| `woocommerce.fulfillment.restore_created` | I | — | Restore only alongside exact original fulfillment operation. |
| `woocommerce.operations.list` | G | — | Dedicated bounded operational profiles absent. |
| `woocommerce.operations.inspect` | G | — | Dedicated bounded operational profiles absent. |
| `woocommerce.operations.update` | G | — | Dedicated bounded operational profiles absent. |
| `woocommerce.operations.restore` | I | — | Restore tied to absent exact operation. |
| `woocommerce.settings.catalog` | G | — | No provider-owned settings catalog or section projection identified. |
| `woocommerce.settings.inspect` | P | wp_woo_get_setting | Single setting read; legacy bounded profile differs. |
| `woocommerce.settings.section.inspect` | G | — | No provider-owned settings catalog or section projection identified. |
| `woocommerce.settings.update` | P | wp_woo_update_setting | No exact profile/fingerprint compatibility claim. |
| `woocommerce.settings.restore` | I | wp_undo_change | Candidate journal does not replay old legacy snapshots. |
| `woocommerce.product.list` | R | wp_woo_list_products | Compare filters/pagination. |
| `woocommerce.product.update` | R | wp_woo_update_product | Native update and undo tested; compare field types. |
| `woocommerce.variation.create` | R | wp_woo_create_variation | Compare parent validation and rollback. |
| `woocommerce.variation.get` | P | wp_woo_list_variations | No exact single variation read found. |
| `woocommerce.variation.list` | R | wp_woo_list_variations | Compare pagination and filters. |
| `woocommerce.variation.update` | R | wp_woo_update_variation | Compare field/parent identity and journal. |
| `wordpress.abilities` | P | cowboy_discover | Dynamic ability registry exposure; legacy bounded descriptor projection differs. |
| `wordpress.ability.execute_approved` | P | dynamic native ability tool | Provider availability, explicit exposure, callback source and permission equivalence not established; no generic bypass. |
| `wordpress.ability.execute` | P | dynamic native ability tool | Provider availability, explicit exposure, callback source and permission equivalence not established; no generic bypass. |
| `wordpress.ability.read` | P | dynamic native ability tool | Provider availability, explicit exposure, callback source and permission equivalence not established; no generic bypass. |
| `yoast.features.inspect` | G | — | No dedicated Yoast feature toggles profile. |
| `yoast.features.update` | G | — | No dedicated Yoast feature toggles profile. |
| `yoast.features.restore` | I | — | Requires exact original feature snapshot. |
| `yoast.native.capabilities` | P | wp_seo_get_provider; cowboy_discover | Generic provider detection and dynamic abilities do not establish Yoast native coverage. |
| `yoast.native.scores` | P | wp_seo_get_meta | Stored scores may overlap; provider-native score contract differs. |
| `yoast.native.post.inspect` | P | wp_seo_get_meta | Canonical subset; dedicated native/private/public-safe contracts not equivalent. |
| `yoast.native.post.update` | P | wp_seo_update_meta | Canonical subset; exact scope and native indexable refresh/legacy guards need provider tests. |
| `yoast.native.post.restore` | I | wp_undo_change | Candidate journal not legacy snapshot compatibility. |
| `yoast.snippet.inspect` | P | wp_seo_get_meta | Canonical subset; dedicated native/private/public-safe contracts not equivalent. |
| `yoast.snippet.update` | P | wp_seo_update_meta | Canonical subset; exact scope and native indexable refresh/legacy guards need provider tests. |
| `yoast.snippet.restore` | I | wp_undo_change | Candidate journal not legacy snapshot compatibility. |
| `yoast.templates.inspect` | G | — | Dedicated SEO templates settings missing. |
| `yoast.templates.update` | G | — | Dedicated SEO templates settings missing. |
| `yoast.templates.restore` | I | — | Requires exact original template snapshot. |
| `yoast.site_representation.inspect` | G | — | Dedicated organization representation settings absent. |
| `yoast.site_representation.update` | G | — | Dedicated organization representation settings absent. |
| `yoast.site_representation.restore` | I | — | Requires exact original site representation snapshot. |
| `yoast.inspect` | P | wp_seo_get_meta | Canonical subset; dedicated native/private/public-safe contracts not equivalent. |
| `yoast.update` | P | wp_seo_update_meta | Canonical subset; exact scope and native indexable refresh/legacy guards need provider tests. |

## Implementation order

1. Preserve existing source, live release, and all existing permissions. No transport alias is sufficient on its own.
2. Prioritize reusable bounded operations: native Additional CSS, exact menu-item patch, exact single-location assignment, single-post literal replacement and Elementor native document update/regeneration. Reuse native file, journal, capabilities and security contracts instead of parallel code.
3. Provider-specific controls: ACF schema, Yoast, GTranslate, SEO/optimizer, WooCommerce and Elementor Pro only for installed, approved providers. Migrate exact field/schema/rollback behavior; do not copy arbitrary option or executable-code routes.
4. Compatibility/release: reconcile legacy idempotency and rollback snapshots, dedicated staging authorization, externally consented ChatGPT OAuth, package update path, role/multisite and supported-version matrix. Preserve legacy when an acceptance gate is unresolved.

## Verified delta after the audited baseline

- `custom_css.inspect`: now related direct route `wp_custom_css_inspect` ([native 49181077421](https://github.com/Yolol100/wordpressconnector/actions/runs/49181077421)), with exact stored CSS, ID and SHA proof for the active disposable theme. Known secret-shaped values are redacted and exact SHA withheld; legacy fingerprint/filtered-CSS semantics, inactive-theme test matrix, and write/patch recovery still need acceptance. Current incremental classification: R=65, P=57, G=78, I=19, total=219. The historical rows above remain pinned to the audited baseline.
- `maintenance.cache_flush` / `maintenance.cache_capabilities`: native OpenLiteSpeed 1.9.5 / LSCache 7.9.5 acceptance [49181167531](https://github.com/Yolol100/wordpressconnector/actions/runs/49181167531) 34/34 with real page cache and exact configured flags. Provider default related-page purge remains documented; only the disposable strict fixture disabled two related-page flags. WP Rocket licensed test, other old maintenance provider paths and exact compatibility remain open, so P classification remains.

## CSS write/patch delta — 2026-12-14

`custom_css.update` and `custom_css.patch`: P, routes `wp_custom_css_update` and `wp_custom_css_patch`. Native 100/100 [49199731239](https://github.com/Yolol100/wordpressconnector/actions/runs/49199731239) proves exact existing plain post reads/writes, named patch, durable pre-write recovery, scoped undo/redo, refusals and simulated pending reconciliation. Legacy can create a CSS post and has a different fingerprint protocol; candidate deliberately refuses creation, preprocessed CSS and ambiguous theme identity. Do not equate these contracts or claim full parity. Incremental R=65/P=59/G=76/I=19, total 219.

## Parallel read-route delta — 2026-12-14

Verified by native HTTP [49207920456](https://github.com/Yolol100/wordpressconnector/actions/runs/49207920456), provider settings [49208653046](https://github.com/Yolol100/wordpressconnector/actions/runs/49208653046) and EWWW [49208931573](https://github.com/Yolol100/wordpressconnector/actions/runs/49208931573).

- G→R: role.list, woocommerce.attribute.list, woocommerce.tax_class.list. Site role read, global attribute enumeration and native tax class enumeration. Not full CRUD parity.
- G→P: option.get, theme_mod.get, cron.list. Core allowlisted scalar reads, restricted active-theme mod read and bounded cron enumeration without raw args.
- P→P, exact direct routes now exist: term.get, comment.get, media.get, menu.get, site.identity.inspect, woocommerce.shipping_zone.get, woocommerce.variation.get. Preserve P for full legacy projection, authorization, fingerprints, or schema differences.
- G→P: yoast.features.inspect, yoast.templates.inspect, yoast.site_representation.inspect, gtranslate.settings.inspect, auto_image_attributes.inspect, optimizer.settings.inspect. Shared wp_provider_settings_inspect uses fixed named profiles, installed active provider version checks and limited safe projection. All five actual providers pass their targeted read tests. No writes or legacy recovery equivalence; no effective frontend-state claim.

Cumulative R=68, P=68, G=64, I=19, total 219. Historical audited rows remain pinned. This is incremental source/route evidence only; never count R as complete verified behavioral equivalence.

## Guarded mutation delta — 2026-12-14

- P→P: site.identity.update now has wp_site_identity_update, single existing title/tagline per operation only; exact four-field fingerprint and scoped undo. Timezone, locale, multi-field atomicity and legacy protocol differ.
- G→P: post.literal_replace now has wp_post_literal_replace, native exact 1–25 literal matches in an ordinary publish/draft page with exact preview fingerprint and guarded recovery. No Elementor, password-protected pages or unsupported markup. Existing broad wp_search_replace remains distinct.
- G→P: gtranslate.settings.update, auto_image_attributes.update, optimizer.settings.update now have shared wp_provider_setting_update with exact tested active versions and one existing allowlisted scalar, no Asset CleanUp write. Native tested four field transitions only. Existing other keys preserved, no generic raw settings or credentials returned or journaled; no full provider write/legacy restore equivalence.

Evidence: [49210294956](https://github.com/Yolol100/wordpressconnector/actions/runs/49210294956), [49210701325](https://github.com/Yolol100/wordpressconnector/actions/runs/49210701325). Cumulative R=68/P=72/G=60/I=19, 219 total. R remains related route, not full behavioral equivalence. No production changes.

## Yoast guarded mutation delta — 2026-12-14

G→P: yoast.features.update, yoast.templates.update, yoast.site_representation.update. Shared wp_provider_setting_update with fixed profiles yoast_features (wpseo) and yoast_titles (wpseo_titles, including company text). Native 42/42 [49211219395](https://github.com/Yolol100/wordpressconnector/actions/runs/49211219395); only existing allowlisted fields, exact tested version 29.0, one field at a time, native schema, capability and sanitizer checks, whole-group preservation, guarded undo/redo. Native keyword analysis, page title and company name transitions verified; no representation type/logo, search-index settings or full legacy multi-field contract. Cumulative R=68/P=75/G=57/I=19 (219). No frontend effect claim.
