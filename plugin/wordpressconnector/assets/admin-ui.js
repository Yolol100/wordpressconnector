/* global wp, WPConnectorAdminUI */
(function (window, document) {
	'use strict';
	const config = window.WPConnectorAdminUI || {};
	const wp = window.wp || {};
	const element = wp.element;
	const components = wp.components;
	const dataViews = wp.dataviews;
	const icons = wp.icons || {};
	const mount = document.getElementById('wpconnector-admin-root');
	if (!mount || !element || !components) return;
	const h = element.createElement;
	const Button = components.Button;
	const Card = components.Card;
	const CardBody = components.CardBody;
	const Heading = components.Heading || components.__experimentalHeading || function (props) {
		const level = props && props.level ? props.level : 2;
		return h('h' + level, null, props && props.children);
	};
	const Icon = components.Icon;
	const DataViews = dataViews && dataViews.DataViews;

	function hidden(name, value) {
		return h('input', { type: 'hidden', name: name, value: value || '' });
	}
	function DataList(props) {
		const [view, setView] = element.useState({
			type: 'table', page: 1, perPage: 8,
			sort: { field: 'time', direction: 'desc' },
			fields: props.fields.map(function (field) { return field.id; })
		});
		if (DataViews) {
			return h(DataViews, {
				data: props.data, fields: props.fields, view: view,
				onChangeView: setView, isLoading: false,
				paginationInfo: {
					totalItems: props.data.length,
					totalPages: Math.max(1, Math.ceil(props.data.length / (view.perPage || 8)))
				}
			});
		}
		return h('ul', { className: 'wpconnector-data-fallback' }, props.data.map(function (item) {
			return h('li', { key: item.id }, h('strong', null, item.action || item.time || ''),
				h('span', null, [item.time, item.result, item.recovery].filter(Boolean).join(' · ')));
		}));
	}
	function ConnectionActions() {
		if (config.outbound) {
			return h('form', { className: 'wpconnector-actions', method: 'post', action: config.adminPostUrl },
				hidden('action', 'wpconnector_outbound_connect'), hidden('_wpnonce', config.outboundNonce),
				config.connected
					? h(Button, { variant: 'secondary', isDestructive: true, type: 'submit', name: 'wpconnector_outbound_decision', value: 'disconnect' }, config.labels.disconnect)
					: h(element.Fragment, null,
						config.ownerIntent ? hidden('wpconnector_outbound_management_nonce', config.ownerNonce) : null,
						h(Button, { variant: 'primary', isLarge: true, type: 'submit', name: 'wpconnector_outbound_decision', value: config.ownerIntent ? 'connect_management' : 'connect' }, config.labels.connect))
			);
		}
		if (config.nativeProfile) {
			if (config.nativeEnabled) {
				return h('form', { className: 'wpconnector-actions', method: 'post', action: config.adminPostUrl },
					hidden('action', 'wpconnector_native_oauth_mode'), hidden('_wpnonce', config.nativeNonce),
					hidden('native_oauth_decision', 'disable'),
					h(Button, { variant: 'secondary', isDestructive: true, type: 'submit' }, config.labels.disconnect));
			}
			return config.connectUrl ? h(Button, { variant: 'primary', isLarge: true, href: config.connectUrl, target: '_blank', rel: 'noreferrer' }, config.labels.connect) : null;
		}
		if (config.paired) {
			return h('form', { className: 'wpconnector-actions', method: 'post', action: config.adminPostUrl },
				hidden('action', 'wpconnector_site_pairing'), hidden('_wpnonce', config.pairingNonce),
				hidden('pairing_decision', 'disable'),
				h(Button, { variant: 'secondary', isDestructive: true, type: 'submit' }, config.labels.disconnect));
		}
		if (config.connectUrl) {
			return h(Button, { variant: 'primary', href: config.connectUrl, target: '_blank', rel: 'noreferrer' }, config.labels.connect);
		}
		return h('form', { className: 'wpconnector-actions', method: 'post', action: config.adminPostUrl },
			hidden('action', 'wpconnector_site_pairing'), hidden('_wpnonce', config.pairingNonce),
			hidden('pairing_decision', 'enable'),
			h(Button, { variant: 'primary', isLarge: true, type: 'submit' }, config.labels.connect));
	}
	function App() {
		const statusIcon = config.connected ? icons.link : icons.linkOff;
		return h('main', { className: 'wpconnector-app' },
			h('header', { className: 'wpconnector-app-header' },
				h('div', null, h(Heading, { level: 1 }, config.labels.title),
					h('p', { className: 'description' }, 'Verbindingsstatus, recente acties en herstelpunten op één plek.')),
				h('span', { className: 'wpconnector-status', 'data-connected': config.connected ? 'true' : 'false' },
					config.connected ? config.labels.connected : config.labels.disconnected)),
			h(Card, { className: 'wpconnector-connection-card' }, h(CardBody, null,
				h('div', { className: 'wpconnector-connection-content' },
					h('div', { className: 'wpconnector-connection-copy' },
						h(Heading, { level: 2 }, config.connected ? config.labels.connected : config.labels.disconnected),
						h('p', null, config.outbound ? (config.connected ? 'De verbinding kan hier direct worden ingetrokken.' : config.ownerDescription) : 'Beheer de toegang voor deze WordPress-website.'),
						config.outbound && !config.connected && config.ownerIntent && Array.isArray(config.ownerActions) && config.ownerActions.length
							? h('details', { className: 'wpconnector-profile-details' },
								h('summary', null, config.ownerDetailsLabel),
								h('ul', { className: 'wpconnector-action-summary' }, config.ownerActions.map(function (action) {
									return h('li', { key: action }, h('code', null, action));
								}))) : null),
					h('div', { className: 'wpconnector-connection-action' },
						statusIcon && Icon ? h(Icon, { icon: statusIcon, size: 32 }) : null,
						h(ConnectionActions))))),
			h('div', { className: 'wpconnector-data-grid' },
				h(Card, null, h(CardBody, null, h(Heading, { level: 2 }, config.labels.log),
					config.events && config.events.length ? h(DataList, { data: config.events, fields: [
						{ id: 'time', label: 'Tijd', type: 'text', enableSorting: true },
						{ id: 'action', label: 'Actie', type: 'text', enableSorting: true },
						{ id: 'result', label: 'Resultaat', type: 'text', enableSorting: true },
						{ id: 'recovery', label: 'Herstel', type: 'text' }
					] }) : h('p', { className: 'description' }, config.labels.emptyLog))),
				h(Card, null, h(CardBody, null, h(Heading, { level: 2 }, config.labels.recovery),
					config.snapshots && config.snapshots.length ? h(DataList, { data: config.snapshots, fields: [
						{ id: 'time', label: 'Aangemaakt', type: 'text', enableSorting: true },
						{ id: 'action', label: 'Bronactie', type: 'text', enableSorting: true },
						{ id: 'available', label: 'Beschikbaar', type: 'boolean' }
					] }) : h('p', { className: 'description' }, config.labels.emptyRecovery))))
		);
	}
	if (element.createRoot) element.createRoot(mount).render(h(App));
	else if (element.render) element.render(h(App), mount);
}(window, document));
