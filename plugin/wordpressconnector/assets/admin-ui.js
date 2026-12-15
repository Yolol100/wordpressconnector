/* global wp, WPConnectorAdminUI */
(function (win, doc) {
    'use strict';

    const mount = doc.getElementById('wpconnector-admin-tabs');
    const config = win.WPConnectorAdminUI;
    const element = win.wp && win.wp.element;
    const Button = win.wp && win.wp.components && win.wp.components.Button;

    // Leave the server-rendered navigation and all settings visible if React
    // is unavailable. No credentials or settings are managed in client state.
    if (!mount || !config || !Array.isArray(config.tabs) ||
        !element || !element.useState || !Button) {
        return;
    }

    const names = config.tabs.map(function (tab) { return tab.name; });
    const tabId = function (name) { return 'wpconnector-tab-' + name; };
    const panelId = function (name) { return 'wpconnector-' + name; };


    if (!names.length || names.some(function (name) { return !doc.getElementById(panelId(name)); })) {
        return;
    }

    function hashName(hash) {
        const name = hash.replace(/^#wpconnector-/, '');
        if (hash === '#' + panelId(name) && names.indexOf(name) !== -1) {
            return name;
        }
        if (hash === '#wpconnector-overview' && names.indexOf('chatgpt') !== -1) {
            return 'chatgpt';
        }
        if (hash === '#wpconnector-github' && names.indexOf('advanced') !== -1) {
            return 'advanced';
        }
        return null;
    }

    function validHash() {
        return hashName(win.location.hash) || names[0];
    }

    function updatePanels(selected) {
        names.forEach(function (name) {
            const panel = doc.getElementById(panelId(name));
            if (!panel) {
                return;
            }
            panel.hidden = selected !== name;
            panel.setAttribute('role', 'tabpanel');
            panel.setAttribute('aria-labelledby', tabId(name));
            panel.setAttribute('tabindex', '0');
        });
    }

    function Navigation() {
        const state = element.useState(validHash);
        const selected = state[0];
        const setSelected = state[1];
        const buttons = element.useRef({});
        const pendingPanelFocus = element.useRef(null);

        element.useEffect(function () {
            updatePanels(selected);
            if (pendingPanelFocus.current === selected) {
                pendingPanelFocus.current = null;
                doc.getElementById(panelId(selected)).focus();
            }
        }, [selected]);

        element.useEffect(function () {
            function handleHashChange() {
                setSelected(validHash());
            }
            function handleSectionLink(event) {
                // Leave modified clicks, external links, forms and disclosure
                // controls to their native browser behavior.
                if (event.defaultPrevented || event.button !== 0 || event.metaKey ||
                    event.ctrlKey || event.shiftKey || event.altKey) {
                    return;
                }
                const link = event.target.closest && event.target.closest('.wpconnector-admin a[href^="#wpconnector-"]');
                const name = link && hashName(link.getAttribute('href'));
                if (!name || link.target || link.hasAttribute('download')) {
                    return;
                }
                event.preventDefault();
                select(name, 'panel');
            }
            win.addEventListener('hashchange', handleHashChange);
            win.addEventListener('popstate', handleHashChange);
            doc.addEventListener('click', handleSectionLink);
            return function () {
                win.removeEventListener('hashchange', handleHashChange);
                win.removeEventListener('popstate', handleHashChange);
                doc.removeEventListener('click', handleSectionLink);
            };
        }, [selected]);

        function select(name, focus) {
            if (names.indexOf(name) === -1) {
                return;
            }
            // Pointer navigation adds history; keyboard roaming replaces the
            // entry so traversing tabs does not flood browser history.
            if (win.location.hash !== '#' + panelId(name)) {
                const method = focus === 'tab' ? 'replaceState' : 'pushState';
                if (win.history && win.history[method]) {
                    win.history[method](null, '', '#' + panelId(name));
                } else {
                    win.location.hash = panelId(name);
                }
            }
            if (focus === 'panel') {
                if (name === selected) {
                    doc.getElementById(panelId(name)).focus();
                } else {
                    pendingPanelFocus.current = name;
                }
            }
            setSelected(name);
            if (focus === 'tab' && buttons.current[name]) {
                buttons.current[name].focus();
            }
        }

        function onKeyDown(event, name) {
            const index = names.indexOf(name);
            let next = index;
            const direction = typeof win.getComputedStyle === 'function' && win.getComputedStyle(mount).direction === 'rtl' ? -1 : 1;
            if (event.key === 'ArrowRight') {
                next = (index + names.length + direction) % names.length;
            } else if (event.key === 'ArrowLeft') {
                next = (index + names.length - direction) % names.length;
            } else if (event.key === 'Home') {
                next = 0;
            } else if (event.key === 'End') {
                next = names.length - 1;
            } else {
                return;
            }
            event.preventDefault();
            select(names[next], 'tab');
        }

        return element.createElement(
            'div',
            { role: 'tablist', className: 'wpconnector-tabs', 'aria-label': config.navLabel },
            config.tabs.map(function (tab) {
                const isActive = selected === tab.name;
                return element.createElement(
                    Button,
                    {
                        key: tab.name,
                        ref: function (node) { buttons.current[tab.name] = node; },
                        id: tabId(tab.name),
                        role: 'tab',
                        type: 'button',
                        variant: 'tertiary',
                        tabIndex: isActive ? 0 : -1,
                        'aria-selected': isActive ? 'true' : 'false',
                        'aria-controls': panelId(tab.name),
                        className: 'wpconnector-tab' + (isActive ? ' is-active' : ''),
                        onClick: function () { select(tab.name, null); },
                        onKeyDown: function (event) { onKeyDown(event, tab.name); }
                    },
                    tab.title
                );
            })
        );
    }

    // Use WordPress components for the filter toolbar. The full escaped
    // server-rendered table stays available when scripts or components fail.
    const table = doc.getElementById('wpconnector-catalog');
    const filters = doc.getElementById('wpconnector-catalog-controls');
    const SearchControl = win.wp.components.SearchControl;
    const SelectControl = win.wp.components.SelectControl;
    if (table && filters && SearchControl && SelectControl) {
        const rows = Array.from(table.querySelectorAll('tbody tr[data-group][data-kind]'));
        const groups = Array.from(new Set(rows.map(function (row) {
            return row.dataset.group;
        }))).sort();
        const groupOptions = [{ label: config.all, value: '' }].concat(groups.map(function (name) {
            return { label: name.replace(/_/g, ' '), value: name };
        }));
        function CatalogFilters() {
            const [query, setQuery] = element.useState('');
            const [group, setGroup] = element.useState('');
            const [kind, setKind] = element.useState('');
            const term = query.trim().toLocaleLowerCase();
            const visible = rows.filter(function (row) {
                return (!group || row.dataset.group === group) &&
                    (!kind || row.dataset.kind === kind) &&
                    (!term || row.textContent.toLocaleLowerCase().includes(term));
            });
            element.useEffect(function () {
                const found = new Set(visible);
                rows.forEach(function (row) { row.hidden = !found.has(row); });
            }, [query, group, kind]);
            return element.createElement('div', null,
                element.createElement('div', { className: 'wpconnector-catalog-filters' },
                    element.createElement(SearchControl, {
                        label: config.search, value: query, onChange: setQuery
                    }),
                    element.createElement(SelectControl, {
                        label: config.all, value: group, options: groupOptions, onChange: setGroup
                    }),
                    element.createElement(SelectControl, {
                        label: config.kind, value: kind, onChange: setKind,
                        options: [
                            { label: config.allKinds, value: '' },
                            { label: config.read, value: 'read' },
                            { label: config.write, value: 'write' }
                        ]
                    })
                ),
                element.createElement('div', { className: 'wpconnector-filter-summary' },
                    element.createElement('p', { className: 'description', role: 'status', 'aria-live': 'polite' },
                        visible.length ? config.visible + ': ' + visible.length + ' / ' + rows.length : config.empty),
                    (query || group || kind) ? element.createElement(Button, {
                        variant: 'tertiary', type: 'button',
                        onClick: function () { setQuery(''); setGroup(''); setKind(''); }
                    }, config.clear) : null
                )
            );
        }
        if (element.createRoot) {
            element.createRoot(filters).render(element.createElement(CatalogFilters));
        } else if (element.render) {
            element.render(element.createElement(CatalogFilters), filters);
        }
    }

    if (element.createRoot) {
        element.createRoot(mount).render(element.createElement(Navigation));
    } else if (element.render) {
        element.render(element.createElement(Navigation), mount);
    }
}(window, document));
