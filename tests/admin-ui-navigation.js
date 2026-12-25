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
const Button = function Button() {};
const Card = function Card() {};
const CardBody = function CardBody() {};
const Heading = function Heading() {};
const Icon = function Icon() {};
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
console.log('WordPress React admin app PASS: single mount, WordPress runtime, DataViews, icons and guarded connection actions.');
