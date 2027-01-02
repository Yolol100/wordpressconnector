'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'plugin', 'wordpressconnector', 'assets', 'admin-ui.js'), 'utf8');
const mount = { id: 'wpconnector-admin-root' };
let rendered = null;
let renderTarget = null;
const element = {
  Fragment: 'fragment',
  createElement(type, props, ...children) { return { type, props: props || {}, children }; },
  useState(initial) { return [initial, () => {}]; },
  createRoot(node) { renderTarget = node; return { render(tree) { rendered = resolve(tree); } }; }
};
function resolve(node) {
  if (Array.isArray(node)) return node.map(resolve);
  if (!node || typeof node !== 'object') return node;
  if (typeof node.type === 'function') return resolve(node.type(node.props || {}));
  node.children = (node.children || []).map(resolve);
  return node;
}
const DataViews = function DataViews() { return { type: 'dataviews' }; };
const Button = 'button';
const Card = 'section';
const CardBody = 'div';
const Heading = 'h2';
const Icon = 'span';
const config = {
  connected: true, outbound: true, nativeProfile: false, nativeEnabled: false, paired: false,
  adminPostUrl: '/wp-admin/admin-post.php', outboundNonce: 'nonce', ownerNonce: 'owner', ownerIntent: true,
  connectUrl: '', pairingNonce: 'pair', nativeNonce: 'native',
  labels: { title: 'Connector', connected: 'Connected', disconnected: 'Disconnected', connect: 'Connect', disconnect: 'Disconnect', log: 'Actions', recovery: 'Recovery', emptyLog: 'No actions', emptyRecovery: 'No recovery points' },
  events: [{ id: 'e1', time: '2026-12-25', action: 'post.update', result: 'completed', recovery: 'snapshot_saved' }],
  snapshots: [{ id: 's1', time: '2026-12-25', action: 'post.update', available: true }]
};
const window = { WPConnectorAdminUI: config, wp: { element, components: { Button, Card, CardBody, Heading, Icon }, dataviews: { DataViews }, icons: { link: {}, linkOff: {} } } };
const document = { getElementById(id) { return id === mount.id ? mount : null; } };
vm.runInNewContext(source, { window, document }, { filename: 'admin-ui.js' });
assert.equal(renderTarget, mount);
assert.ok(rendered);
assert.equal(rendered.type, 'main');
assert.equal(rendered.props.className, 'wpconnector-app');
assert.ok(source.includes('wp.dataviews'));
assert.ok(source.includes('wp.icons'));
assert.ok(source.includes('wp.components'));
assert.ok(source.includes('wpconnector_outbound_connect'));
assert.ok(source.includes('wpconnector_native_oauth_mode'));
assert.ok(source.includes('wpconnector_site_pairing'));
assert.ok(!source.includes('ReactDOM'));
assert.ok(!source.includes('createElement(\'table\''));
// Both disconnected profiles expose the server-localized exact owner intent;
// no management nonce or disclosure is synthesized on the read-only path.
config.connected=false;
config.ownerDescription='Local read and change consent';
config.ownerActions=['connector.batch','site.identity.update'];
config.ownerDetailsLabel='Profile details';
vm.runInNewContext(source,{window,document});
let renderedText=JSON.stringify(rendered);
assert.ok(renderedText.includes(config.ownerDescription));
assert.ok(renderedText.includes('site.identity.update'));
assert.ok(renderedText.includes('connect_management'));
assert.ok(renderedText.includes('wpconnector_outbound_management_nonce'));
config.ownerDescription='Local inventory consent only';config.ownerActions=['connector.actions'];
vm.runInNewContext(source,{window,document});
renderedText=JSON.stringify(rendered);
assert.ok(renderedText.includes(config.ownerDescription));
assert.ok(renderedText.includes('connector.actions'));
assert.ok(renderedText.includes('connect_management'));
assert.ok(renderedText.includes('wpconnector_outbound_management_nonce'));
assert.ok(!renderedText.includes('site.identity.update'));
assert.ok(!renderedText.includes('Local read and change consent'));
config.ownerDescription='Site identity only';config.ownerActions=[];config.ownerIntent=false;
vm.runInNewContext(source,{window,document});
renderedText=JSON.stringify(rendered);
assert.ok(renderedText.includes(config.ownerDescription));
assert.ok(!renderedText.includes('connect_management'));
assert.ok(!renderedText.includes('wpconnector_outbound_management_nonce'));
assert.ok(!renderedText.includes('site.identity.update'));

console.log('WordPress React admin app PASS: single mount, WordPress runtime, DataViews, icons and guarded connection actions.');
