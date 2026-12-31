'use strict';
// Read-only projection of the daemon's confirmed matches. Never infer matching or cost basis.
window.SaleMatches = (() => {
    const trimDecimal = value => ClientView.decimal(value);
    // Each inspector owns its graph; opening one must not detach the market graph's observer.
    function create() {
    let scope, selection = null, page = 0, mounted = null, expanded = null;
    const pageSize = 8;
    const node = (tag, value = '', css = '') => {
        const el = document.createElement(tag);
        el.className = css;
        el.textContent = value;
        return el;
    };
    const key = (side, id) => JSON.stringify([side, String(id)]);
    // Exact addition for display only: never round base quantities through binary floats.
    function sum(values) {
        let total = 0n, scale = 0;
        for (const value of values) {
            const s = String(value ?? '');
            if (s.length > 4096 || !/^-?\d+(?:\.\d+)?$/.test(s)) return null;
            const decimals = s.split('.')[1]?.length || 0;
            if (decimals > scale) { total *= 10n ** BigInt(decimals - scale); scale = decimals; }
            total += BigInt(s.replace('.', '')) * 10n ** BigInt(scale - decimals);
        }
        const sign = total < 0n ? '-' : '';
        const digits = (total < 0n ? -total : total).toString().padStart(scale + 1, '0');
        return sign + (scale ? digits.slice(0, -scale) + '.' + digits.slice(-scale) : digits);
    }
    function unmount() {
        if (!mounted) return;
        expanded = new Set([...mounted.details.querySelectorAll('details[open]')].map(el => el.dataset.sale));
        mounted.observer.disconnect();
        mounted = null;
    }
    function reset() { unmount(); scope = undefined; selection = null; page = 0; expanded = null; }
    function mount(parent, report, market, identity, {label, num: formatNumber, pct: formatPercent}) {
        const num = value => trimDecimal(formatNumber(value));
        const pct = value => trimDecimal(formatPercent(value));
        unmount();
        if (scope !== identity) { scope = identity; selection = null; page = 0; expanded = null; }
        const [base, quote] = market.symbol.split('/');
        const sales = [...(report.sales || [])].reverse();
        const buys = new Map(), links = [];
        for (const sale of sales) {
            const groups = new Map();
            for (const match of sale.matches || []) {
                const id = String(match.lot_id);
                if (!buys.has(id)) buys.set(id, {id, rows: []});
                buys.get(id).rows.push(match);
                if (!groups.has(id)) groups.set(id, []);
                groups.get(id).push(match);
            }
            for (const [id, rows] of groups) links.push({buy: id, sell: String(sale.id), quantity: sum(rows.map(r => r.quantity))});
        }
        const buyList = [...buys.values()];
        const keys = new Set([...buyList.map(b => key('buy', b.id)), ...sales.map(s => key('sell', s.id))]);
        if (selection && !keys.has(selection)) { selection = null; expanded = null; }
        page = Math.max(0, Math.min(page, Math.ceil(buyList.length / pageSize) - 1));
        const root = node('section', '', 'sm-view');
        root.setAttribute('aria-label', label('match_graph'));
        const toolbar = node('div', '', 'op-top');
        const all = node('button', label('match_all'), 'btn btn-sm btn-outline-secondary');
        all.type = 'button';
        all.dataset.focus = JSON.stringify(['matches', identity, 'all']);
        toolbar.append(all);
        const caption = node('p', label('match_scope'), 'subtle sm-caption');
        const columns = node('div', '', 'sm-columns');
        columns.append(node('strong', label('match_buys')), node('strong', label('match_sells')));
        const graph = node('div', '', 'sm-graph');
        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('aria-hidden', 'true');
        graph.append(svg);
        const details = node('div', '', 'sm-details');
        details.setAttribute('aria-live', 'polite');
        const summary = node('p', '', 'sm-selection');
        const paging = node('div', '', 'op-top sm-paging');
        root.append(toolbar, caption, columns, graph, paging, summary, details);
        parent.append(root);
        let buttons = [];
        const remaining = b => {
            const values = [...new Set(b.rows.map(r => r.remaining).filter(v => v != null).map(num))];
            return values.length === 1 ? values[0] : '—';
        };
        function select(value) {
            selection = value;
            expanded = null;
            const chosen = value ? JSON.parse(value) : null;
            if (chosen?.[0] === 'buy') page = Math.floor(buyList.findIndex(b => b.id === chosen[1]) / pageSize);
            build();
            buttons.find(b => b.dataset.key === value)?.focus({preventScroll: true});
        }
        function square(side, id, quantity, extra, sale = null, order = null) {
            const b = node('button', '', 'sm-node ' + side);
            b.type = 'button';
            b.dataset.key = key(side, id);
            b.dataset.focus = JSON.stringify(['matches', identity, side, String(id)]);
            const title = node('strong', label(side) + ' #' + id);
            title.title = title.textContent;
            b.append(title, node('span', label('match_quantity')), node('span', num(quantity) + ' ' + base), node('small', extra));
            if (sale) {
                const percent = sale.percent == null || !Number.isFinite(Number(sale.percent)) ? '—'
                    : (Number(sale.percent) > 0 ? '+' : '') + pct(sale.percent);
                b.append(node('small', label('match_return') + ' ' + percent, 'sm-return'));
                if (order) b.append(node('small', label('match_unfilled') + ' ' + num(order.remaining) + ' ' + base));
                b.title = label('profit') + ' ' + num(sale.profit) + ' ' + quote + ' · ' + label('match_return') + ' ' + percent;
            }
            b.setAttribute('aria-label', [...b.children].map(child => child.textContent).join(' · '));
            b.onclick = () => select(b.dataset.key);
            graph.append(b);
            buttons.push(b);
            observer.observe(b);
        }
        function build() {
            for (const b of buttons) { observer.unobserve(b); b.remove(); }
            buttons = [];
            const chosen = selection ? JSON.parse(selection) : null;
            const sellSelected = chosen?.[0] === 'sell';
            const linked = sellSelected ? new Set(links.filter(l => l.sell === chosen[1]).map(l => l.buy)) : null;
            const visibleBuys = sellSelected ? buyList.filter(b => linked.has(b.id))
                : buyList.slice(page * pageSize, (page + 1) * pageSize);
            for (const b of visibleBuys) {
                square('buy', b.id, sum(b.rows.map(r => r.quantity)), label('match_inventory') + ' ' + remaining(b) + ' ' + base);
            }
            for (const sale of sales) {
                const order = (market.orders || []).find(o => String(o.id) === String(sale.id) && o.side === 'sell');
                square('sell', sale.id, sale.quantity, label('profit') + ' ' + num(sale.profit_display ?? sale.profit) + ' ' + quote, sale, order);
            }
            paging.replaceChildren();
            if (!sellSelected && buyList.length > pageSize) {
                const prev = node('button', '←', 'btn btn-sm btn-outline-secondary');
                const next = node('button', '→', 'btn btn-sm btn-outline-secondary');
                prev.type = next.type = 'button';
                prev.setAttribute('aria-label', label('match_previous'));
                next.setAttribute('aria-label', label('match_next'));
                prev.disabled = page === 0;
                next.disabled = (page + 1) * pageSize >= buyList.length;
                prev.onclick = () => { page--; build(); prevFocus(); };
                next.onclick = () => { page++; build(); prevFocus(); };
                paging.append(prev, node('span', label('match_buys') + ' ' + (page * pageSize + 1) + '–' + Math.min((page + 1) * pageSize, buyList.length) + ' / ' + buyList.length), next);
            }
            update();
        }
        function prevFocus() { paging.querySelector('button:not(:disabled)')?.focus(); }
        function update() {
            all.setAttribute('aria-pressed', String(selection === null));
            const chosen = selection ? JSON.parse(selection) : null;
            const relevant = links.filter(l => !chosen || (chosen[0] === 'buy' ? l.buy === chosen[1] : l.sell === chosen[1]));
            const connected = new Set(relevant.flatMap(l => [key('buy', l.buy), key('sell', l.sell)]));
            for (const b of buttons) {
                b.setAttribute('aria-pressed', String(b.dataset.key === selection));
                b.classList.toggle('sm-muted', !!selection && !connected.has(b.dataset.key));
            }
            summary.textContent = chosen ? label(chosen[0]) + ' #' + chosen[1] : label('match_all');
            if (chosen?.[0] === 'buy') {
                const b = buys.get(chosen[1]);
                summary.textContent += ' · ' + label('cost') + ' ' + num(sum(b.rows.map(r => r.cost))) + ' ' + quote +
                    ' · ' + label('profit') + ' ' + num(sum(b.rows.map(r => r.profit))) + ' ' + quote + ' · ' + label('match_scope_short');
            }
            details.replaceChildren();
            for (const sale of sales) {
                if (chosen?.[0] === 'sell' && String(sale.id) !== chosen[1]) continue;
                const rows = (sale.matches || []).filter(r => chosen?.[0] !== 'buy' || String(r.lot_id) === chosen[1]);
                if (!rows.length) continue;
                const card = document.createElement('details');
                card.className = 'op-sale panel';
                card.dataset.sale = String(sale.id);
                card.open = expanded ? expanded.has(String(sale.id)) : !!chosen;
                card.append(node('summary', label('sell') + ' #' + sale.id + ' · ' + num(sale.quantity) + ' ' + base +
                    (new Set(sale.matches.map(l => num(l.price))).size === 1 ? ' × ' + num(sale.matches[0].price) + ' ' + quote : '') +
                    ' · ' + num(sale.profit) + ' ' + quote + ' (' + pct(sale.percent) + ')'));
                if (chosen?.[0] === 'buy') card.append(node('small', label('match_sale_totals'), 'subtle'));
                for (const lot of rows) {
                    const row = node('div', '', 'op-stack');
                    row.append(node('strong', label('buy') + ' #' + lot.lot_id + ' → ' + num(lot.quantity) + ' ' + base +
                        ' · ' + label('match_sold_at') + ' ' + num(lot.price) + ' ' + quote),
                    node('small', label('match_inventory') + ' ' + num(lot.remaining) + ' ' + base + ' · ' + label('cost') + ' ' + num(lot.cost) +
                        ' ' + quote + ' · ' + label('profit') + ' ' + num(lot.profit) + ' ' + quote + ' (' + pct(lot.percent) + ')', 'subtle'));
                    card.append(row);
                }
                details.append(card);
            }
            draw();
        }
        function draw() {
            const width = graph.clientWidth;
            if (!width || !buttons.length) return;
            // Let every bubble grow to its wrapped content, then route links using
            // its measured centre. Long IDs and decimal amounts must remain visible.
            const gap = Math.min(64, width * .2), rowGap = 26;
            const size = Math.min(240, Math.max(1, (width - gap) / 2));
            for (const b of buttons) b.style.width = size + 'px';
            const left = buttons.filter(b => b.classList.contains('buy'));
            const right = buttons.filter(b => b.classList.contains('sell'));
            const heights = new Map(buttons.map(b => [b, Math.ceil(b.getBoundingClientRect().height)]));
            const columnHeight = list => list.reduce((total, b) => total + heights.get(b), 0) + Math.max(0, list.length - 1) * rowGap;
            const height = Math.max(columnHeight(left), columnHeight(right));
            graph.style.height = height + 'px';
            const points = new Map();
            for (const [column, list] of [left, right].entries()) {
                let y = (height - columnHeight(list)) / 2;
                for (const b of list) {
                    const x = column ? width - size : 0, h = heights.get(b);
                    Object.assign(b.style, {left: x + 'px', top: y + 'px'});
                    points.set(b.dataset.key, {x: x + (column ? 0 : size), y: y + h / 2});
                    y += h + rowGap;
                }
            }
            svg.replaceChildren();
            const labelY = [];
            for (const l of links) {
                const a = points.get(key('buy', l.buy)), b = points.get(key('sell', l.sell));
                if (!a || !b) continue;
                const active = !selection || selection === key('buy', l.buy) || selection === key('sell', l.sell);
                const path = document.createElementNS(svg.namespaceURI, 'path');
                const middle = (a.x + b.x) / 2;
                path.setAttribute('d', `M ${a.x} ${a.y} C ${middle} ${a.y}, ${middle} ${b.y}, ${b.x} ${b.y}`);
                path.setAttribute('class', active ? 'sm-edge' : 'sm-edge sm-muted');
                const title = document.createElementNS(svg.namespaceURI, 'title');
                title.textContent = label('buy') + ' #' + l.buy + ' → ' + label('sell') + ' #' + l.sell + ': ' + num(l.quantity) + ' ' + base;
                path.append(title);
                svg.append(path);
                // Label selected links when they fit; exact quantities always remain in the text below.
                const value = num(l.quantity) + ' ' + base, y = (a.y + b.y) / 2 - 7;
                if (selection && active && value.length * 7 < b.x - a.x - 8 && labelY.every(v => Math.abs(v - y) > 16)) {
                    const caption = document.createElementNS(svg.namespaceURI, 'text');
                    caption.setAttribute('x', String(middle));
                    caption.setAttribute('y', String(y));
                    caption.setAttribute('text-anchor', 'middle');
                    caption.textContent = value;
                    svg.append(caption);
                    labelY.push(y);
                }
            }
        }
        all.onclick = () => select(null);
        const observer = new ResizeObserver(draw);
        observer.observe(graph);
        mounted = {observer, details};
        build();
    }
    return {mount, unmount, reset, sum};
    }
    return {...create(), create, trimDecimal};
})();
