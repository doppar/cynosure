(() => {
    const { base, manage, site } = document.body.dataset;
    const canManage = manage === '1';
    const REFRESH = 5000;
    const SVG = 'http://www.w3.org/2000/svg';
    const byId = (id) => document.getElementById(id);
    const view = byId('view');
    const dialog = byId('dialog');
    const tip = byId('tip');

    function fill(node, props, children) {
        for (const [name, value] of Object.entries(props ?? {})) {
            if (value === null || value === undefined || value === false) continue;
            if (name.startsWith('on')) node.addEventListener(name.slice(2), value);
            else node.setAttribute(name, value === true ? '' : value);
        }

        node.append(...children.flat(Infinity).filter((child) => child !== null && child !== undefined && child !== false));

        return node;
    }

    const h = (tag, props, ...children) => fill(document.createElement(tag), props, children);
    const s = (tag, props, ...children) => fill(document.createElementNS(SVG, tag), props, children);

    const ICONS = {
        activity: 'M3 12h4l3 8 4-16 3 8h4',
        list: 'M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01',
        cross: 'M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0zM15 9l-6 6M9 9l6 6',
        check: 'M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0zM8 12.5l2.7 2.7L16 9.8',
        clock: 'M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0zM12 7v5l3.5 2',
        cpu: 'M6 6h12v12H6zM10 10h4v4h-4zM9 2v4M15 2v4M9 18v4M15 18v4M2 9h4M2 15h4M18 9h4M18 15h4',
        bell: 'M6 9a6 6 0 0 1 12 0c0 6 2.5 7 2.5 7h-17S6 15 6 9zM10 20a2.2 2.2 0 0 0 4 0',
        leave: 'M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M8 8l-4 4 4 4M4 12h11',
        bolt: 'M13 3L5 13.5h6L10 21l8-10.5h-6z',
        warning: 'M12 4L2.8 20h18.4zM12 10v4.5M12 17.2h.01',
        layers: 'M12 3l9 5-9 5-9-5zM3 13l9 5 9-5',
        pause: 'M9 5v14M15 5v14',
        play: 'M7 4.5v15l12-7.5z',
        trash: 'M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5',
        retry: 'M20 5v5h-5M20 10a8.2 8.2 0 1 0 .3 4.5',
        search: 'M17 11a6 6 0 1 1-12 0 6 6 0 0 1 12 0zM15.5 15.5L20 20',
        up: 'M12 19V5M6 11l6-6 6 6',
        down: 'M12 5v14M6 13l6 6 6-6',
        close: 'M6 6l12 12M18 6L6 18',
        sun: 'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM12 2v2M12 20v2M2 12h2M20 12h2M5 5l1.4 1.4M17.6 17.6L19 19M19 5l-1.4 1.4M6.4 17.6L5 19',
        moon: 'M20 14.5A8.5 8.5 0 0 1 9.5 4 8.5 8.5 0 1 0 20 14.5z',
        screen: 'M3 4h18v12H3zM8 20h8M12 16v4',
    };

    const icon = (name, size = 16) => s('svg', {
        viewBox: '0 0 24 24', width: size, height: size, fill: 'none', stroke: 'currentColor', 'stroke-width': 2,
        'stroke-linecap': 'square', 'stroke-linejoin': 'miter', 'aria-hidden': 'true', class: 'cy-icon',
    }, s('path', { d: ICONS[name] }));

    const number = new Intl.NumberFormat('en');
    const compact = new Intl.NumberFormat('en', { notation: 'compact', maximumFractionDigits: 1 });
    const count = (value) => (value >= 10000 ? compact : number).format(value);

    function duration(ms) {
        if (ms === null) return '–';
        if (ms > 0 && ms < 1000) return `${Math.max(1, Math.floor(ms))} ms`;
        if (ms < 59500) return `${Number((ms / 1000).toFixed(ms < 9950 ? 1 : 0))} s`;

        const total = Math.round(ms / 1000);
        const pair = (big, small, bigUnit, smallUnit) => (small ? `${big} ${bigUnit} ${small} ${smallUnit}` : `${big} ${bigUnit}`);

        if (total < 3600) return pair(Math.floor(total / 60), total % 60, 'm', 's');
        if (total < 172800) return pair(Math.floor(total / 3600), Math.floor((total % 3600) / 60), 'h', 'm');

        return `${Math.floor(total / 86400)} days`;
    }

    const runtime = (ms) => (ms !== null && ms < 1 ? '< 1 ms' : duration(ms));
    const seconds = (value) => (value === null ? '–' : duration(value * 1000));
    const memory = (bytes) => `${Math.round(bytes / 1048576)} MB`;
    const fullTime = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'medium' });

    function time(at) {
        const age = Math.max(0, Math.floor(Date.now() / 1000) - at);
        const text = age < 5 ? 'just now' : `${seconds(age)} ago`;

        return h('time', { title: fullTime.format(at * 1000), datetime: new Date(at * 1000).toISOString() }, text);
    }

    const shortClass = (name) => name.split('\\').pop();

    class RequestError extends Error {}

    async function request(path, params = {}, method = 'GET') {
        const filled = Object.entries(params).filter(([, value]) => value !== null && value !== undefined && value !== '');
        const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        const options = { method, headers, credentials: 'same-origin' };
        let url = `${base}/${path}`;

        if (method === 'GET') {
            const query = new URLSearchParams(filled).toString();
            url += query ? `?${query}` : '';
        } else {
            headers['X-CSRF-TOKEN'] = document.querySelector('meta[name="csrf-token"]').content;
            options.body = new URLSearchParams(filled);
        }

        let response;

        try {
            response = await fetch(url, options);
        } catch {
            throw new RequestError('The server cannot be reached.');
        }

        const body = await response.json().catch(() => null);

        if (response.ok && body) return body;
        if (response.status === 419 || response.status === 401 || response.redirected) {
            throw new RequestError('Your session has ended. Reload the page and log in again.');
        }
        if (response.status === 403) throw new RequestError('You are not allowed to do this.');

        throw new RequestError(body?.message ?? `The server answered with error ${response.status}.`);
    }

    function toast(message, isError = false) {
        const node = h('div', { class: `cy-toast${isError ? ' cy-toast--error' : ''}` }, message);
        byId('toasts').append(node);
        setTimeout(() => node.remove(), isError ? 9000 : 4500);
    }

    function openDialog(small, ...children) {
        dialog.className = `cy-dialog${small ? ' cy-dialog--small' : ''}`;
        dialog.replaceChildren(...children);
        if (!dialog.open) dialog.showModal();
    }

    function ask(title, text, action, isDanger = false) {
        return new Promise((resolve) => {
            let answer = false;
            const confirm = () => { answer = true; dialog.close(); };

            openDialog(true,
                h('h2', { id: 'dialog-title' }, title),
                h('p', null, text),
                h('div', { class: 'cy-dialog__actions' },
                    h('button', { type: 'button', class: 'cy-button', onclick: () => dialog.close() }, 'Cancel'),
                    h('button', { type: 'button', class: `cy-button ${isDanger ? 'cy-button--danger' : 'cy-button--primary'}`, onclick: confirm }, action)));
            dialog.addEventListener('close', () => resolve(answer), { once: true });
        });
    }

    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });

    async function act(button, path, params, message) {
        if (button) button.disabled = true;

        try {
            await request(`actions/${path}`, params, 'POST');
            toast(message);

            return true;
        } catch (error) {
            toast(error.message, true);

            return false;
        } finally {
            if (button) button.disabled = false;
            refresh();
        }
    }

    const BADGES = {
        processed: ['Done', 'good'], released: ['Will retry', 'warn'], failed: ['Failed', 'bad'], lost: ['Took too long', 'warn'],
        idle: ['Idle', ''], busy: ['Busy', 'good'], paused: ['Paused', 'warn'], stalled: ['Stuck', 'bad'], gone: ['Lost', 'bad'],
        running: ['Running', 'good'], noworker: ['No worker', 'bad'], empty: ['Empty', ''],
    };

    function badge(name) {
        const [label, tone] = BADGES[name] ?? [name, ''];

        return h('span', { class: `cy-badge${tone ? ` cy-badge--${tone}` : ''}` }, h('i'), label);
    }

    function button(label, key, onclick, style = '', name = null) {
        return h('button', { type: 'button', class: `cy-button cy-button--small ${style}`, 'data-key': key, onclick }, name ? icon(name, 14) : null, label);
    }

    function table(columns, rows, empty) {
        if (rows.length === 0) return h('div', { class: 'cy-empty' }, icon('layers', 22), h('p', null, empty));

        return h('div', { class: 'cy-scroll' }, h('table', null,
            h('thead', null, h('tr', null, columns.map(([label, isNumber]) => h('th', { scope: 'col', class: isNumber ? 'num' : null }, label)))),
            h('tbody', null, rows.map((cells) => h('tr', null, cells.map((cell, index) => h('td', { class: columns[index][1] ? 'num' : null }, cell)))))));
    }

    function card(title, text, ...children) {
        return h('section', { class: 'cy-card' },
            h('div', { class: 'cy-card__header' }, h('div', null, h('h2', null, title), text ? h('p', null, text) : null)),
            children);
    }

    function select(label, key, value, options, onchange) {
        return h('select', { class: 'cy-input', 'aria-label': label, 'data-key': key, onchange: (event) => onchange(event.target.value) },
            options.map(([option, text]) => h('option', { value: option, selected: option === value }, text)));
    }

    function jobName(name, detail, onclick) {
        const props = { class: 'cy-job', title: name };

        return [
            onclick ? h('button', { ...props, type: 'button', onclick }, shortClass(name)) : h('div', props, shortClass(name)),
            detail ? h('div', { class: 'cy-muted' }, detail) : null,
        ];
    }

    function iconButton(label, key, onclick, name, style = '') {
        return h('button', { type: 'button', class: `cy-button cy-button--icon ${style}`, 'data-key': key, 'aria-label': label, title: label, onclick }, icon(name, 15));
    }

    function segments(label, key, value, options, onchoose) {
        return h('div', { class: 'cy-tabs', role: 'group', 'aria-label': label }, options.map(([option, text]) =>
            h('button', { type: 'button', 'data-key': `${key}-${option}`, 'aria-pressed': String(value === option), onclick: () => onchoose(option) }, text)));
    }

    function meter(share, tone = '') {
        const fillBar = h('i');
        fillBar.style.width = `${share > 0 ? Math.max(3, Math.min(100, share * 100)) : 0}%`;

        return h('span', { class: `cy-meter ${tone}`, 'aria-hidden': 'true' }, fillBar);
    }

    const queueName = (connection, queue) => (state.connections.length > 1 ? `${queue} (${connection})` : queue);

    function showTip(slot, title, lines) {
        const box = slot.getBoundingClientRect();
        tip.replaceChildren(h('p', null, title), ...lines.map(([color, value, label]) => {
            const key = h('i');
            key.style.background = color;

            return h('div', null, key, h('strong', null, value), ` ${label}`);
        }));
        tip.hidden = false;

        const left = box.left + box.width / 2 - tip.offsetWidth / 2;
        tip.style.left = `${Math.min(Math.max(8, left), innerWidth - tip.offsetWidth - 8)}px`;
        tip.style.top = `${Math.max(8, box.top - tip.offsetHeight - 8)}px`;
    }

    const hideTip = () => { tip.hidden = true; };

    function niceStep(maximum, steps) {
        const rough = Math.max(maximum, 1) / steps;
        const power = 10 ** Math.floor(Math.log10(rough));

        return Math.max(1, [1, 2, 5, 10].map((factor) => factor * power).find((step) => step >= rough));
    }

    function durationStep(maximum, steps) {
        const rough = maximum / steps;
        const minute = 60000;
        const choices = [minute, 2 * minute, 5 * minute, 10 * minute, 30 * minute, 60 * minute, 180 * minute, 360 * minute, 1440 * minute];

        return rough <= 30000 ? niceStep(maximum, steps) : choices.find((step) => step >= rough) ?? Math.ceil(rough / choices.at(-1)) * choices.at(-1);
    }

    function when(at, step) {
        const options = step >= 10800 ? { month: 'short', day: 'numeric' } : { hour: '2-digit', minute: '2-digit' };

        return new Intl.DateTimeFormat(undefined, options).format(at * 1000);
    }

    function span(at, step) {
        const day = { month: 'short', day: 'numeric' };
        const clock = { hour: '2-digit', minute: '2-digit' };

        return new Intl.DateTimeFormat(undefined, step >= 1800 ? { ...day, ...clock } : clock).formatRange(at * 1000, (at + step) * 1000);
    }

    /**
     * @param {{ name: string, data: object, parts: Array<{ key: string, label: string, color: string }>, format: Function, isTime?: boolean, isLine?: boolean, isWide?: boolean }} chart
     */
    function draw({ name, data, parts, format, isTime, isLine, isWide }) {
        const width = Math.max(260, chartWidth(isWide));
        const height = isWide ? 250 : 180;
        const [left, right, top, bottom] = [46, 4, 10, 22];
        const slot = (width - left - right) / data.series.length;
        const total = (row) => parts.reduce((sum, part) => sum + (row[part.key] ?? 0), 0);
        const peak = Math.max(...data.series.map(total), 0);
        const step = (isTime ? durationStep : niceStep)(peak, isWide ? 4 : 3);
        const maximum = Math.max(step, Math.ceil(peak / step) * step);
        const y = (value) => top + (1 - value / maximum) * (height - top - bottom);
        const x = (index) => left + slot * index;
        const svg = s('svg', { viewBox: `0 0 ${width} ${height}`, height, role: 'group', 'aria-label': name });

        for (let value = 0; value <= maximum; value += step) {
            svg.append(
                s('line', { class: 'grid', x1: left, x2: width - right, y1: y(value), y2: y(value) }),
                s('text', { x: left - 8, y: y(value) + 4, 'text-anchor': 'end' }, format(value)));
        }

        const every = Math.ceil(data.series.length / Math.max(2, Math.floor((width - left) / 80)));
        data.series.forEach((row, index) => {
            if (index % every === 0 && x(index) + slot / 2 < width - 24) {
                svg.append(s('text', { x: x(index) + slot / 2, y: height - 4, 'text-anchor': 'middle' }, when(row.at, data.step)));
            }
        });

        if (isLine) drawLine(svg, data.series, parts[0], (index) => x(index) + slot / 2, y, height - bottom);
        else drawColumns(svg, data.series, parts, x, y, slot);

        data.series.forEach((row, index) => {
            const title = span(row.at, data.step);
            const lines = parts.map((part) => [part.color, row[part.key] === null ? 'No data' : format(row[part.key]), part.label]);
            const show = (event) => showTip(event.currentTarget, title, lines);

            svg.append(s('rect', {
                class: 'slot', x: x(index), y: top, width: slot, height: height - top - bottom, tabindex: index === data.series.length - 1 ? 0 : -1,
                role: 'img', 'aria-label': `${title}: ${lines.map(([, value, label]) => `${value} ${label}`).join(', ')}`,
                onpointerenter: show, onfocus: show, onpointerleave: hideTip, onblur: hideTip,
                onkeydown: (event) => {
                    const next = { ArrowLeft: event.currentTarget.previousElementSibling, ArrowRight: event.currentTarget.nextElementSibling }[event.key];
                    if (next?.classList.contains('slot')) { event.preventDefault(); next.focus(); }
                },
            }));
        });

        return svg;
    }

    function drawColumns(svg, series, parts, x, y, slot) {
        const width = Math.min(24, Math.max(1, slot - 2));

        series.forEach((row, index) => {
            const at = x(index) + (slot - width) / 2;
            const shown = parts.filter((part) => row[part.key] > 0);
            let from = 0;

            shown.forEach((part, position) => {
                const bottomEdge = y(from) - (position > 0 ? 2 : 0);
                const topEdge = Math.min(y(from + row[part.key]), bottomEdge - 2);
                from += row[part.key];

                const path = `M${at},${bottomEdge}V${topEdge}H${at + width}V${bottomEdge}Z`;
                const node = s('path', { d: path });
                node.style.fill = part.color;
                svg.append(node);
            });
        });
    }

    function drawLine(svg, series, part, x, y, floor) {
        const runs = [[]];

        series.forEach((row, index) => {
            if (row[part.key] === null) runs.push([]);
            else runs.at(-1).push([x(index), y(row[part.key])]);
        });

        runs.filter((run) => run.length > 0).forEach((run) => {
            if (run.length === 1) {
                const dot = s('rect', { x: run[0][0] - 4, y: run[0][1] - 4, width: 8, height: 8 });
                dot.style.fill = part.color;
                svg.append(dot);

                return;
            }

            const points = run.map((point) => point.join(',')).join('L');
            const area = s('path', { d: `M${points}L${run.at(-1)[0]},${floor}L${run[0][0]},${floor}Z`, class: 'area' });
            area.style.fill = part.color;
            svg.append(area);

            const line = s('path', { d: `M${points}`, fill: 'none', 'stroke-width': 2, 'stroke-linejoin': 'miter' });
            line.style.stroke = part.color;
            svg.append(line);
        });
    }

    function chartWidth(isWide) {
        const inner = view.clientWidth;
        const columns = isWide || matchMedia('(max-width: 1180px)').matches ? 1 : 3;

        return (inner - 16 * (columns - 1)) / columns - 38;
    }

    function spark(values, color) {
        const known = values.map((value, index) => [index, value]).filter(([, value]) => value !== null);

        if (known.length < 2 || known.every(([, value]) => value === 0)) return h('span', { class: 'cy-spark' });

        const peak = Math.max(...known.map(([, value]) => value), 1);
        const points = known.map(([index, value]) => `${((index / (values.length - 1)) * 100).toFixed(2)},${(30 - (value / peak) * 28).toFixed(2)}`).join('L');
        const area = s('path', { d: `M${points}L${(known.at(-1)[0] / (values.length - 1)) * 100},32L${(known[0][0] / (values.length - 1)) * 100},32Z`, class: 'area' });
        const line = s('path', { d: `M${points}`, fill: 'none', 'stroke-width': 1.5, 'vector-effect': 'non-scaling-stroke' });
        area.style.fill = color;
        line.style.stroke = color;

        return s('svg', { class: 'cy-spark', viewBox: '0 0 100 32', preserveAspectRatio: 'none', 'aria-hidden': 'true' }, area, line);
    }

    const openTables = new Set();

    function chartCard(chart, text, hint = null) {
        const isEmpty = hint !== null && chart.data.series.every((row) => chart.parts.every((part) => row[part.key] === null));
        const details = h('details', { open: openTables.has(chart.name), ontoggle: (event) => openTables[event.target.open ? 'add' : 'delete'](chart.name) },
            h('summary', { 'data-key': `table-${chart.name}` }, 'Show as a table'),
            h('div', null, table([['Time'], ...chart.parts.map((part) => [part.label, true])],
                [...chart.data.series].reverse().map((row) => [span(row.at, chart.data.step), ...chart.parts.map((part) => (row[part.key] === null ? '–' : chart.format(row[part.key])))]), '')));

        const legend = chart.parts.length < 2 ? null : h('div', { class: 'cy-legend' }, chart.parts.map((part) => {
            const key = h('i');
            key.style.background = part.color;

            return h('span', null, key, part.label);
        }));

        return h('section', { class: 'cy-card' },
            h('div', { class: 'cy-card__header' }, h('div', null, h('h2', null, chart.name), h('p', null, text)), legend),
            isEmpty ? h('p', { class: 'cy-hint' }, hint) : h('div', { class: 'cy-chart' }, draw(chart), details));
    }

    let state = { connections: [], alerts: 0 };
    const DEFAULTS = { range: '1h', connection: '', queue: '', job: '', status: '', search: '' };
    const choices = { ...DEFAULTS };
    const RANGES = [['1h', '1 hour'], ['6h', '6 hours'], ['24h', '24 hours'], ['7d', '7 days'], ['30d', '30 days']];

    const allQueues = () => state.connections.flatMap((connection) => connection.queues.map((queue) => ({ ...queue, connection: connection.name })));
    const allWorkers = () => state.connections.flatMap((connection) => connection.workers);
    const sum = (rows, key) => rows.reduce((total, row) => total + row[key], 0);
    const share = (failed, processed) => (failed + processed ? `${((failed / (failed + processed)) * 100).toFixed(1)}%` : '–');

    function readAddress() {
        const params = new URLSearchParams(location.search);
        Object.keys(DEFAULTS).forEach((name) => { choices[name] = params.get(name) ?? DEFAULTS[name]; });
        if (!RANGES.some(([range]) => range === choices.range)) choices.range = DEFAULTS.range;
    }

    function addressOf(name) {
        const params = new URLSearchParams(Object.entries(choices).filter(([key, value]) => value !== DEFAULTS[key]));

        return `${base}${name ? `/${name}` : ''}${params.size ? `?${params}` : ''}`;
    }

    function choose(changes) {
        Object.assign(choices, changes);
        history.replaceState(null, '', addressOf(page));
        extra = [];
        refresh(true);
    }

    function queueSelect() {
        const queues = allQueues();
        const options = queues.map((queue) => [JSON.stringify([queue.connection, queue.name]), queueName(queue.connection, queue.name)]);
        const chosen = choices.queue ? JSON.stringify([choices.connection, choices.queue]) : '';

        if (chosen && !options.some(([option]) => option === chosen)) options.push([chosen, choices.queue]);

        return select('Queue', 'queue', chosen, [['', 'All queues'], ...options], (value) => {
            const [connection, queue] = value ? JSON.parse(value) : ['', ''];
            choose({ connection, queue });
        });
    }

    const jobChip = () => (choices.job ? h('button', {
        type: 'button', class: 'cy-chip', 'data-key': 'job', title: choices.job, 'aria-label': `Remove the filter ${shortClass(choices.job)}`, onclick: () => choose({ job: '' }),
    }, shortClass(choices.job), icon('close', 13)) : null);

    let typing = 0;
    const searchBox = () => h('label', { class: 'cy-search' }, icon('search', 15), h('input', {
        type: 'search', class: 'cy-input', 'data-key': 'search', placeholder: 'Job name or full id', 'aria-label': 'Search jobs', value: choices.search,
        oninput: ({ target }) => {
            clearTimeout(typing);
            typing = setTimeout(() => choose({ search: target.value.trim() }), 300);
        },
    }));

    const filterParams = () => ({ connection: choices.connection, queue: choices.queue, job: choices.job });

    function change(now, before, isGoodUp) {
        if (now === null || !before) return h('span', { class: 'cy-delta' }, 'Nothing to compare yet');

        const percent = ((now - before) / before) * 100;
        const isSame = Math.abs(percent) < 0.5;
        const tone = isSame || isGoodUp === null ? '' : (percent > 0) === isGoodUp ? 'cy-delta--good' : 'cy-delta--bad';
        const text = isSame ? 'No change' : `${Math.abs(percent) >= 1000 ? 'over 999' : Math.abs(percent).toFixed(0)}%`;

        return h('span', { class: `cy-delta ${tone}` }, isSame ? null : icon(percent > 0 ? 'up' : 'down', 13), h('b', null, text), isSame ? null : ` ${percent > 0 ? 'more' : 'less'} than before`);
    }

    function health() {
        const queues = allQueues();
        const workers = allWorkers();
        const alive = workers.filter((worker) => worker.status !== 'lost');
        const lonely = queues.filter((queue) => queue.ready > 0 && queue.workers === 0 && !queue.paused);
        const paused = queues.filter((queue) => queue.paused);
        const problems = [
            ...state.connections.filter((connection) => connection.error).map((connection) => `The connection ${connection.name} cannot be read: ${connection.error}`),
            ...workers.filter((worker) => worker.status === 'stalled').map((worker) => `Worker ${worker.host}, process ${worker.pid}, is stuck on ${shortClass(worker.jobClass ?? 'a job')}.`),
            ...(lonely.length ? [`Jobs are waiting without a worker in ${lonely.map((queue) => queueName(queue.connection, queue.name)).join(', ')}.`] : []),
        ];
        const notes = [
            ...(state.alerts ? [`${state.alerts} open ${state.alerts === 1 ? 'alert' : 'alerts'}.`] : []),
            ...(paused.length ? [`Paused: ${paused.map((queue) => queueName(queue.connection, queue.name)).join(', ')}.`] : []),
        ];
        const tone = problems.length ? 'bad' : notes.length ? 'warn' : 'good';
        const title = { bad: 'Your queues need attention', warn: 'Running, with something to look at', good: 'Everything is running' }[tone];
        const ready = sum(queues, 'ready');
        const figure = (label, value, note) => h('div', null, h('dt', null, label), h('dd', null, value), h('p', null, note));

        return h('section', { class: `cy-card cy-health cy-health--${tone}` },
            h('div', { class: 'cy-health__state' },
                h('span', { class: 'cy-health__icon' }, icon(tone === 'good' ? 'check' : 'warning', 34)),
                h('div', null, h('h2', null, title), [...problems, ...notes].slice(0, 4).map((text) => h('p', null, text)),
                    tone === 'good' ? h('p', null, alive.length ? 'No problems found.' : 'No jobs are waiting and no worker is running.') : null)),
            h('dl', { class: 'cy-health__now' },
                figure('Waiting', count(ready), `${count(sum(queues, 'delayed'))} delayed`),
                figure('Running', count(sum(queues, 'reserved')), 'jobs right now'),
                figure('Workers', count(alive.length), `${count(alive.filter((worker) => worker.status === 'busy').length)} busy`),
                figure('Speed', count(Math.round(sum(queues, 'perMinute') * 10) / 10), 'jobs per minute')));
    }

    function tiles({ totals, previous, series }) {
        const tile = (name, label, value, note, delta, values, color) => h('section', { class: 'cy-card cy-tile' },
            h('p', { class: 'cy-tile__label' }, icon(name, 15), label),
            h('p', { class: 'cy-tile__value' }, value),
            delta, h('p', { class: 'cy-tile__note' }, note), spark(values, color));
        const column = (key) => series.map((row) => row[key]);

        return h('div', { class: 'cy-tiles' },
            tile('check', 'Jobs done', count(totals.processed), `${count(totals.released)} retried along the way`, change(totals.processed, previous.processed, null), column('processed'), 'var(--chart-ok)'),
            tile('cross', 'Jobs failed', count(totals.failed), `${share(totals.failed, totals.processed)} of all jobs`, change(totals.failed, previous.failed, false), column('failed'), 'var(--chart-failed)'),
            tile('bolt', 'Average run time', runtime(totals.runtime), `Longest ${runtime(totals.runtimeMax)}`, change(totals.runtime, previous.runtime, false), column('runtime'), 'var(--chart-ok)'),
            tile('clock', 'Average wait', seconds(totals.wait), `Longest ${seconds(totals.waitMax)}`, change(totals.wait, previous.wait, false), column('wait'), 'var(--chart-ok)'));
    }

    function errorCard(errors) {
        return card('Why jobs fail', 'Grouped by error, most frequent first', errors.length === 0
            ? h('div', { class: 'cy-empty' }, icon('check', 22), h('p', null, 'No failed jobs in this period.'))
            : h('ul', { class: 'cy-errors' }, errors.map((error) => h('li', null,
                h('b', { class: 'cy-errors__count' }, count(error.failures)),
                h('div', null,
                    h('p', { class: 'cy-job' }, shortClass(error.exceptionClass ?? 'Unknown error')),
                    h('p', { class: 'cy-muted cy-clamp' }, error.message ?? ''),
                    h('p', { class: 'cy-muted' }, `${shortClass(error.jobClass)}, last `, time(error.lastAt))),
                canManage ? button('Retry', `errors-${error.connection}-${error.jobClass}-${error.exceptionClass}`, () => many(error.connection, 'retry', `Retry every failed ${shortClass(error.jobClass)}?`, { job: error.jobClass }), '', 'retry') : null))));
    }

    const pages = {
        '': {
            title: 'Overview',
            intro: 'How your queues are doing right now.',
            load: () => request('data/throughput', { range: choices.range, ...filterParams() }),
            render(data) {
                const inMs = { ...data, series: data.series.map((row) => ({ ...row, wait: row.wait === null ? null : row.wait * 1000 })) };
                const busiest = Math.max(...data.jobs.map((job) => job.processed + job.failed), 1);

                return [
                    health(),
                    h('div', { class: 'cy-filters' }, segments('Time range', 'range', choices.range, RANGES, (range) => choose({ range })), queueSelect(), jobChip()),
                    tiles(data),
                    chartCard({
                        name: 'Jobs', data, format: count, isWide: true,
                        parts: [{ key: 'processed', label: 'Done', color: 'var(--chart-ok)' }, { key: 'failed', label: 'Failed', color: 'var(--chart-failed)' }],
                    }, 'Finished in each period'),
                    h('div', { class: 'cy-charts' },
                        chartCard({
                            name: 'Wait time', data: inMs, format: duration, isTime: true, isLine: true,
                            parts: [{ key: 'wait', label: 'average wait', color: 'var(--chart-ok)' }],
                        }, 'Before a job starts, on average'),
                        chartCard({
                            name: 'Run time', data, format: duration, isTime: true, isLine: true,
                            parts: [{ key: 'runtime', label: 'average run time', color: 'var(--chart-ok)' }],
                        }, 'Of a job, on average'),
                        chartCard({
                            name: 'Waiting jobs', data, format: count, isLine: true,
                            parts: [{ key: 'waiting', label: 'waiting at most', color: 'var(--chart-ok)' }],
                        }, 'The highest number in each period', choices.job
                            ? 'Waiting jobs are counted per queue, so this chart is empty while you look at one job type.'
                            : 'This chart fills up when your scheduler runs the cynosure:check command every minute.')),
                    queueCard(),
                    h('div', { class: 'cy-split' },
                        card('Job types', 'Choose one to see only its numbers', table(
                            [['Job'], ['Done', true], ['Failed', true], ['Run time', true], ['Wait', true]],
                            data.jobs.map((job) => [
                                [jobName(job.jobClass, null, () => choose({ job: job.jobClass })), meter((job.processed + job.failed) / busiest)],
                                count(job.processed), job.failed ? h('span', { class: 'cy-bad' }, count(job.failed)) : '0', runtime(job.runtime), seconds(job.wait),
                            ]),
                            'No jobs ran in this period.')),
                        errorCard(data.errors)),
                ];
            },
        },

        jobs: {
            title: 'Jobs',
            intro: 'The jobs your workers ran most recently.',
            load: (after) => request('data/jobs', { status: choices.status, search: choices.search, ...filterParams(), after }),
            list: 'jobs',
            render(data, jobs) {
                return [
                    h('div', { class: 'cy-filters' },
                        searchBox(),
                        segments('Result', 'status', choices.status, [['', 'All'], ...['processed', 'released', 'failed', 'lost'].map((status) => [status, BADGES[status][0]])], (status) => choose({ status })),
                        queueSelect(), jobChip()),
                    h('section', { class: 'cy-card' }, table(
                        [['Job'], ['Result'], ['Queue'], ['Attempt', true], ['Waited', true], ['Run time', true], ['Finished', true]],
                        jobs.map((job) => [
                            jobName(job.jobClass, job.message ? `${shortClass(job.exceptionClass ?? '')}: ${job.message}` : job.jobId, () => choose({ job: job.jobClass })),
                            badge(job.status), queueName(job.connection, job.queue), job.attempt, seconds(job.waited), runtime(job.runtime), time(job.finishedAt),
                        ]),
                        choices.search || choices.status || choices.job || choices.queue ? 'No jobs match your filters.' : 'No jobs yet. They appear here a few seconds after a worker ran them.'), more(data)),
                    h('p', { class: 'cy-muted' }, 'On a busy queue only some of the finished jobs are listed. Failed jobs are always listed, and the overview counts every job.'),
                ];
            },
        },

        failed: {
            title: 'Failed jobs',
            intro: 'Jobs that used up all their attempts.',
            load: (after) => request('data/failed', { connection: choices.connection, queue: choices.queue, after }),
            list: 'jobs',
            render(data, jobs) {
                const queues = [...new Set([...(state.connections.find((item) => item.name === data.connection)?.queues ?? []).map((queue) => queue.name), ...jobs.map((job) => job.queue)])];
                const where = choices.queue ? `the queue ${choices.queue}` : `the connection ${data.connection}`;

                return [
                    h('div', { class: 'cy-filters' },
                        state.connections.length > 1 ? select('Connection', 'connection', data.connection, state.connections.map((item) => [item.name, item.name]), (connection) => choose({ connection, queue: '' })) : null,
                        select('Queue', 'queue', choices.queue, [['', 'All queues'], ...queues.map((queue) => [queue, queue])], (queue) => choose({ connection: data.connection, queue })),
                        canManage && jobs.length > 0 ? h('div', { class: 'cy-filters__end' },
                            button('Retry all', 'retry-all', () => many(data.connection, 'retry', `Retry every failed job of ${where}?`), '', 'retry'),
                            button('Delete all', 'delete-all', () => many(data.connection, 'delete', `Delete every failed job of ${where}?`), 'cy-button--danger', 'trash')) : null),
                    h('section', { class: 'cy-card' }, table(
                        [['Job'], ['Queue'], ['Failed', true], ...(canManage ? [['', true]] : [])],
                        jobs.map((job) => [
                            jobName(job.jobClass, job.message.replace(/ in \S+:\d+$/, ''), () => inspect(data.connection, job.id)),
                            job.queue, time(job.failedAt),
                            ...(canManage ? [h('div', { class: 'cy-actions' },
                                button('Retry', `retry-${job.id}`, (event) => retry(event.currentTarget, data.connection, job), '', 'retry'),
                                iconButton('Delete', `delete-${job.id}`, () => remove(data.connection, job), 'trash', 'cy-button--danger'))] : []),
                        ]),
                        'No failed jobs.'), more(data)),
                ];
            },
        },

        workers: {
            title: 'Workers',
            intro: 'The processes that run your jobs.',
            load: async () => ({}),
            render() {
                return state.connections.map((connection) => h('section', { class: 'cy-card' },
                    h('div', { class: 'cy-card__header' },
                        h('div', null, h('h2', null, connection.name), h('p', null, `${connection.workers.filter((worker) => worker.status !== 'lost').length} running`)),
                        canManage && connection.workers.length > 0 ? button('Restart workers', `restart-${connection.name}`, () => restart(connection.name), '', 'retry') : null),
                    connection.error ? h('p', { class: 'cy-empty' }, connection.error) : table(
                        [['Worker'], ['Status'], ['Queues'], ['Current job'], ['Jobs run', true], ['Failed', true], ['Memory', true], ['Started', true]],
                        connection.workers.map((worker) => [
                            [h('div', { class: 'cy-job' }, worker.host), h('div', { class: 'cy-muted' }, `Process ${worker.pid}`)],
                            [badge(worker.status === 'lost' ? 'gone' : worker.status), worker.status === 'lost' ? h('div', { class: 'cy-muted' }, 'Last seen ', time(worker.lastSeenAt)) : null],
                            h('div', { class: 'cy-tags' }, worker.queues.map((queue) => h('span', { class: 'cy-tag' }, queue))),
                            worker.jobClass && worker.jobStartedAt ? jobName(worker.jobClass, `for ${seconds(Math.max(0, state.now - worker.jobStartedAt))}`) : '–',
                            count(worker.processed), count(worker.failed), memory(worker.memory), time(worker.startedAt),
                        ]),
                        'No worker is running. Start one with: php pool queue:run')));
            },
        },

        alerts: {
            title: 'Alerts',
            intro: 'Problems found by the cynosure:check command.',
            load: () => request('data/alerts'),
            render(data) {
                return [
                    card('Open', null, table([['Problem'], ['Queue'], ['Since', true]],
                        data.open.map((alert) => [alert.message, alert.queue ? queueName(alert.connection, alert.queue) : alert.connection, time(alert.openedAt)]), 'No open problems.')),
                    card('Solved', null, table([['Problem'], ['Queue'], ['Lasted', true], ['Solved', true]],
                        data.resolved.map((alert) => [alert.message, alert.queue ? queueName(alert.connection, alert.queue) : alert.connection, seconds(alert.resolvedAt - alert.openedAt), time(alert.resolvedAt)]), 'Nothing here yet.')),
                ];
            },
        },
    };

    function queueCard() {
        const queues = allQueues();
        const longest = Math.max(...queues.map((queue) => queue.ready), 1);
        const status = (queue) => (queue.paused ? 'paused' : queue.workers > 0 ? 'running' : queue.ready > 0 ? 'noworker' : 'empty');
        const timeLeft = (queue) => {
            if (queue.ready === 0) return 'Nothing waiting';
            if (queue.paused || queue.workers === 0 || queue.perMinute === 0) return 'Not moving';

            return `Empty in about ${seconds(Math.ceil((queue.ready / queue.perMinute) * 60))}`;
        };
        const buttons = (queue) => {
            const target = { connection: queue.connection, queue: queue.name };
            const key = `${queue.connection}-${queue.name}`;

            return h('div', { class: 'cy-actions' },
                queue.ready + queue.delayed > 0 ? iconButton(`Clear ${queue.name}`, `clear-${key}`, () => clear(queue), 'trash', 'cy-button--danger') : null,
                queue.paused
                    ? button('Resume', `pause-${key}`, (event) => act(event.currentTarget, 'resume', target, `${queue.name} is running again.`), '', 'play')
                    : button('Pause', `pause-${key}`, () => pause(queue), '', 'pause'));
        };

        return card('Queues', 'What is waiting right now', table(
            [['Queue'], ['Status'], ['Waiting'], ['Running', true], ['Next job waits', true], ['Speed', true], ['Workers', true], ...(canManage ? [['', true]] : [])],
            queues.map((queue) => [
                [h('button', { type: 'button', class: 'cy-job', onclick: () => choose({ connection: queue.connection, queue: queue.name }) }, queue.name),
                    state.connections.length > 1 ? h('div', { class: 'cy-muted' }, queue.connection) : null],
                badge(status(queue)),
                h('div', { class: 'cy-waiting' },
                    h('p', null, h('b', null, count(queue.ready)), queue.delayed ? h('span', { class: 'cy-muted' }, ` + ${count(queue.delayed)} delayed`) : null),
                    meter(queue.ready / longest, status(queue) === 'noworker' ? 'cy-meter--bad' : '')),
                count(queue.reserved), seconds(queue.wait),
                [h('div', null, `${count(queue.perMinute)} / min`), h('div', { class: 'cy-muted' }, timeLeft(queue))],
                count(queue.workers), ...(canManage ? [buttons(queue)] : []),
            ]),
            'No queues yet. They appear here when you dispatch a job.'));
    }

    function more(data) {
        return data.next ? h('div', { class: 'cy-more' }, button('Load more', 'more', loadMore)) : null;
    }

    async function pause(queue) {
        if (await ask(`Pause ${queue.name}?`, 'Workers finish their current job and then leave this queue alone. New jobs are kept until you resume it.', 'Pause')) {
            act(null, 'pause', { connection: queue.connection, queue: queue.name }, `${queue.name} is paused.`);
        }
    }

    async function clear(queue) {
        const text = `All ${count(queue.ready + queue.delayed)} jobs in it are deleted without running, and cannot be brought back. A job that is running now may finish, but is not retried.`;

        if (await ask(`Clear ${queue.name}?`, text, 'Delete the jobs', true)) {
            act(null, 'clear', { connection: queue.connection, queue: queue.name }, `${queue.name} is empty.`);
        }
    }

    async function restart(connection) {
        if (await ask('Restart the workers?', 'Each worker stops after its current job. Your process manager, such as Supervisor, has to start it again.', 'Restart')) {
            act(null, 'restart', { connection }, 'Workers stop after their current job.');
        }
    }

    const retry = (button, connection, job) => act(button, 'retry', { connection, id: job.id }, `${shortClass(job.jobClass)} is back on its queue.`);

    async function remove(connection, job) {
        if (await ask('Delete this failed job?', `${shortClass(job.jobClass)} can then no longer be retried.`, 'Delete', true)) {
            act(null, 'delete', { connection, id: job.id }, 'The failed job is deleted.');
        }
    }

    let isRunningMany = false;

    async function many(connection, action, question, filter = { queue: choices.queue }) {
        const isDelete = action === 'delete';
        const text = isDelete ? 'They can then no longer be retried.' : 'They are put back on their queues and run again.';

        if (isRunningMany || !(await ask(question, text, isDelete ? 'Delete all' : 'Retry all', isDelete))) return;

        const live = byId('live-text');
        let [after, until, done, skipped] = [null, null, 0, 0];
        isRunningMany = true;

        try {
            do {
                const result = await request(`actions/${action}-many`, { connection, ...filter, after, until }, 'POST');
                done += result.affected;
                skipped += result.skipped;
                ({ next: after, until } = result);
                live.textContent = `${count(done)} jobs ${isDelete ? 'deleted' : 'retried'}…`;
            } while (after);

            toast(`${count(done)} jobs ${isDelete ? 'deleted' : 'retried'}.${skipped ? ` ${count(skipped)} could not be changed.` : ''}`);
        } catch (error) {
            toast(`${error.message} ${count(done)} jobs were changed before that.`, true);
        } finally {
            isRunningMany = false;
            extra = [];
            refresh();
        }
    }

    async function inspect(connection, id) {
        let job;

        try {
            job = await request('data/failed-job', { connection, id });
        } catch (error) {
            toast(error.message, true);

            return;
        }

        const rows = [['Queue', job.queue], ['Connection', job.connection], ['Job ID', job.jobId ?? '–'], ['Attempts allowed', job.tries ?? '–'], ['Failed', fullTime.format(job.failedAt * 1000)]];

        openDialog(false,
            h('h2', { id: 'dialog-title' }, job.jobClass),
            h('dl', null, rows.map(([label, value]) => [h('dt', null, label), h('dd', null, String(value))])),
            h('pre', { tabindex: 0 }, job.exception),
            h('div', { class: 'cy-dialog__actions' },
                canManage ? h('button', { type: 'button', class: 'cy-button cy-button--danger', onclick: () => { dialog.close(); remove(connection, job); } }, 'Delete') : null,
                canManage ? h('button', { type: 'button', class: 'cy-button', onclick: async (event) => { if (await retry(event.currentTarget, connection, job)) dialog.close(); } }, 'Retry') : null,
                h('button', { type: 'button', class: 'cy-button cy-button--primary', onclick: () => dialog.close() }, 'Close')));
    }

    let page = '';
    let current = null;
    let extra = [];
    let run = 0;
    let timer = 0;
    let isPaused = false;

    const planRefresh = () => { timer = setTimeout(() => { if (!document.hidden && !isPaused) refresh(); }, REFRESH); };

    const pageOf = (path) => {
        const name = path.slice(base.length).replace(/^\/+|\/+$/g, '');

        return name in pages ? name : '';
    };

    function render() {
        const focused = document.activeElement?.closest?.('#view [data-key]');
        const active = focused?.dataset.key;
        const typed = focused?.matches('input') ? [focused.value, focused.selectionStart] : null;
        const { list } = pages[page];
        const scrolls = [...view.querySelectorAll('.cy-scroll, .cy-chart details > div')].map((node) => [node.scrollLeft, node.scrollTop]);

        hideTip();
        view.replaceChildren(...pages[page].render(current, list ? [...current[list], ...extra] : []).flat(Infinity).filter(Boolean));
        [...view.querySelectorAll('.cy-scroll, .cy-chart details > div')].forEach((node, index) => {
            [node.scrollLeft, node.scrollTop] = scrolls[index] ?? [0, 0];
        });

        const again = active ? [...view.querySelectorAll('[data-key]')].find((node) => node.dataset.key === active) : null;
        again?.focus({ preventScroll: true });

        if (again && typed) {
            [again.value] = typed;
            again.setSelectionRange(typed[1], typed[1]);
        }
    }

    function renderFrame() {
        const failed = state.connections.reduce((sum, connection) => sum + connection.failed, 0);

        for (const [name, value] of [['failed', failed], ['alerts', state.alerts]]) {
            const node = document.querySelector(`[data-count="${name}"]`);
            node.textContent = count(value);
            node.hidden = value === 0;
        }
    }

    async function refresh(isChange = false) {
        clearTimeout(timer);
        const mine = ++run;
        const keepsList = extra.length > 0 && !isChange;

        if (isChange) view.dataset.loading = '';

        try {
            const [newState, data] = await Promise.all([request('data/state'), keepsList ? current : pages[page].load()]);

            if (mine !== run) return;

            state = newState;
            current = data;
            renderFrame();
            render();
            byId('notice').hidden = true;
            byId('live').dataset.state = isPaused ? 'paused' : 'live';
            if (!isRunningMany) byId('live-text').textContent = isPaused ? 'Updates are paused' : 'Live';
        } catch (error) {
            if (mine !== run) return;

            if (!(error instanceof RequestError)) console.error(error);
            byId('notice').textContent = error instanceof RequestError ? error.message : 'This page could not be drawn.';
            byId('notice').hidden = false;
            byId('live').dataset.state = 'broken';
            byId('live-text').textContent = 'Not up to date';
        } finally {
            if (mine === run) {
                delete view.dataset.loading;
                planRefresh();
            }
        }
    }

    async function loadMore(event) {
        event.currentTarget.disabled = true;
        const mine = ++run;
        clearTimeout(timer);

        try {
            const data = await pages[page].load(current.next);

            if (mine !== run) return;

            extra = [...extra, ...data[pages[page].list]];
            current = { ...current, next: data.next };
            render();
        } catch (error) {
            toast(error.message, true);
        } finally {
            if (mine === run) planRefresh();
        }
    }

    function show(name, isFirst = false) {
        page = name;
        extra = [];
        current = null;
        byId('title').textContent = pages[name].title;
        byId('intro').textContent = pages[name].intro;
        document.title = `${pages[name].title} - ${site}`;
        document.querySelectorAll('.cy-sidebar [data-page]').forEach((link) => {
            if (link.dataset.page === name) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });

        view.replaceChildren(h('div', { class: 'cy-skeleton' }), h('div', { class: 'cy-skeleton cy-skeleton--tall' }), h('div', { class: 'cy-skeleton cy-skeleton--tall' }));

        if (!isFirst) {
            byId('title').focus();
            scrollTo(0, 0);
        }

        refresh(true);
    }

    document.addEventListener('click', (event) => {
        const link = event.target.closest?.('a[data-page]');

        if (!link || event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;

        event.preventDefault();
        Object.assign(choices, { status: '', search: '' });
        history.pushState(null, '', addressOf(link.dataset.page));
        show(link.dataset.page);
    });

    addEventListener('popstate', () => { readAddress(); show(pageOf(location.pathname)); });
    document.addEventListener('visibilitychange', () => { if (!document.hidden && !isPaused) refresh(); });

    let resizing = 0;
    addEventListener('resize', () => {
        clearTimeout(resizing);
        resizing = setTimeout(() => { if (current && page === '') render(); }, 150);
    });

    byId('live').addEventListener('click', () => {
        isPaused = !isPaused;
        byId('live').setAttribute('aria-pressed', String(!isPaused));
        byId('live').dataset.state = isPaused ? 'paused' : 'live';
        byId('live-text').textContent = isPaused ? 'Updates are paused' : 'Live';

        if (!isPaused) refresh();
    });

    const themes = document.querySelectorAll('[data-theme-choice]');
    const markTheme = () => themes.forEach((choice) => choice.setAttribute('aria-pressed', String(choice.dataset.themeChoice === (document.documentElement.dataset.theme ?? 'system'))));

    themes.forEach((choice) => choice.addEventListener('click', () => {
        document.documentElement.dataset.theme = choice.dataset.themeChoice;
        markTheme();

        try {
            localStorage.setItem('cynosure-theme', choice.dataset.themeChoice);
        } catch {
            toast('Your browser does not allow this page to remember the theme.', true);
        }
    }));

    document.querySelectorAll('[data-icon]').forEach((node) => node.replaceWith(icon(node.dataset.icon, 17)));
    markTheme();
    readAddress();
    show(pageOf(location.pathname), true);
})();
