# Private site read delegation (candidate only)

The central MCP gateway may prepare empty-payload read plans for exactly
`site.identity.inspect` and `connector.discover`. These are the two actions
permitted by the native WordPress OAuth read boundary in MCP/Controller.php.
No central write scope is enabled.

A new optional tool, `wordpress_site_read_execute`, is registered only if
the operator has supplied a separately verified private Worker service binding
named `SITE_READ_BROKER`. Neither default nor staging configuration supplies
this binding. **Do not bind an unverified broker or deploy this candidate.**
The service implementation and site credentials are not part of this change.

## Broker contract

- Only a private service binding, no public route or fallback fetch.
- POST to the fixed internal path `/v1/read`; body contains exactly the
  verified registry tenant, subject, site ID, canonical HTTPS origin, allowlisted
  action, empty payload, `dry_run:true` and `confirm:false`.
- Independently validate current enrolled identity, site grant, administrator
  consent, origin ownership, and a separately scoped WordPress credential.
  Never forward the central bearer, accept an arbitrary URL, use GitHub OIDC
  outside its trusted workflow, or infer a grant from a site presence response.
- Use the exact site MCP resource, DNS/public-IP protection on every request,
  verified TLS, no redirects, and the native Connector policy/capability gate.
  Keep credentials outside source, request files, browser output and logs.
- Success is HTTP 200 application/json with exactly the fields
  `ok:true`, `tenant_id`, `subject`, `site_id`, `origin`, `action`, and
  `result` (a bounded redacted object from the native action, not a fabricated
  success). The gateway checks the returned identity, a 64 KiB stream bound,
  a five-second deadline and the current grant again before disclosure.
- Rejection, wrong origin/identity, invalid data, timeout or revocation must
  fail closed. No automatic retry or mutation.

## Before enabling the private binding

Implement the private broker and credential lifecycle, obtain explicit site
administrator consent and independently verify origin/pairing. Confirm the
native WordPress release actually supports the two OAuth reads. Run the
existing default and staging Miniflare suites, extend the runtime fixture to
cover the real private binding, then test a designated authorized staging site
with valid and revoked credentials. Also complete ChatGPT connection and real
tool discovery. The unit tests in this change use a synthetic binding and are
not evidence of WordPress or Cloudflare deployment.

Broader content, Elementor, ACF, WooCommerce, SEO, plugin/theme management and
mutations require their own native action, scope, capability, payload,
approval, readback and rollback contracts. No general management or write
permission is implied by this adapter.
