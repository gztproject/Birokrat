import { Controller } from '@hotwired/stimulus';

const SVG = 'http://www.w3.org/2000/svg';
// Context years are gray; a dash pattern tells them apart without relying on color.
const DASHES = ['2 4', '12 6', '8 4 2 4', '1 6'];
const CHART_HEIGHT = 260;
const MARGIN = { top: 12, right: 12, bottom: 28, left: 56 };

function svg(name, attributes = {}, text = null) {
    const element = document.createElementNS(SVG, name);
    Object.entries(attributes).forEach(([key, value]) => element.setAttribute(key, String(value)));
    if (text !== null) {
        element.textContent = text;
    }

    return element;
}

function html(name, className = '', text = null) {
    const element = document.createElement(name);
    if (className) {
        element.className = className;
    }
    if (text !== null) {
        element.textContent = text;
    }

    return element;
}

const sum = (values) => values.reduce((total, value) => total + value, 0);

/** Whole euros, grouped the way the other reports print amounts. */
const money = {
    format(value) {
        const rounded = Math.round(value);
        const digits = String(Math.abs(rounded)).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00a0');

        return `${rounded < 0 ? '-' : ''}${digits}\u00a0€`;
    },
};

/** Round axis bounds and steps so gridlines land on readable amounts. */
function niceScale(min, max) {
    const low = Math.min(0, min);
    const high = Math.max(0, max);
    const span = high - low || 1;
    const rough = span / 4;
    const magnitude = 10 ** Math.floor(Math.log10(rough));
    const step = [1, 2, 2.5, 5, 10].map((factor) => factor * magnitude).find((candidate) => candidate >= rough);
    const ticks = [];
    for (let tick = Math.floor(low / step) * step; tick < high + step - 1e-9; tick += step) {
        ticks.push(Math.round(tick * 100) / 100);
    }

    return { min: ticks[0], max: ticks[ticks.length - 1], ticks };
}

export default class extends Controller {
    static targets = [
        'content', 'empty', 'years', 'mode', 'granularity', 'tileLabel', 'tileValue', 'tileNote',
        'title', 'legend', 'chart', 'tooltip', 'bars', 'table', 'clients', 'clientsNote',
    ];

    static values = { data: Object, labels: Object, locale: { type: String, default: 'sl' } };

    connect() {
        this.years = this.dataValue.years ?? [];
        if (this.years.length === 0) {
            this.contentTarget.hidden = true;
            this.emptyTarget.hidden = false;

            return;
        }
        this.currentYear = this.dataValue.currentYear;
        this.chosen = new Set(this.years.slice(-5));
        this.mode = 'compare';
        this.granularity = 'month';
        this.percent = new Intl.NumberFormat(this.localeValue, { style: 'percent', maximumFractionDigits: 1 });
        this.compact = new Intl.NumberFormat(this.localeValue, { notation: 'compact', maximumFractionDigits: 1 });
        const monthName = new Intl.DateTimeFormat(this.localeValue, { month: 'short', timeZone: 'UTC' });
        this.monthNames = Array.from({ length: 12 }, (_, month) => monthName.format(new Date(Date.UTC(2020, month, 1))));

        this.years.forEach((year) => {
            const chip = html('button', 'btn btn-sm btn-outline-secondary', String(year));
            chip.type = 'button';
            chip.dataset.year = String(year);
            chip.addEventListener('click', () => this.toggleYear(year));
            this.yearsTarget.append(chip);
        });
        this.resizeObserver = new ResizeObserver(() => this.render());
        this.resizeObserver.observe(this.chartTarget.parentElement);
        this.render();
    }

    disconnect() {
        this.resizeObserver?.disconnect();
    }

    toggleYear(year) {
        if (!this.chosen.has(year)) {
            this.chosen.add(year);
        } else if (this.chosen.size > 1) {
            this.chosen.delete(year);
        }
        this.render();
    }

    setMode(event) {
        this.mode = event.params.mode;
        this.render();
    }

    setGranularity(event) {
        this.granularity = event.params.granularity;
        this.render();
    }

    /** A year's amounts per chosen period: 12 months or 4 quarters. */
    periods(kind, year) {
        const months = this.dataValue[kind][year] ?? Array(12).fill(0);
        if (this.granularity === 'month') {
            return months;
        }

        return [0, 1, 2, 3].map((quarter) => sum(months.slice(quarter * 3, quarter * 3 + 3)));
    }

    periodNames() {
        return this.granularity === 'month' ? this.monthNames : [1, 2, 3, 4].map((quarter) => this.labelsValue.quarter + quarter);
    }

    render() {
        const years = this.years.filter((year) => this.chosen.has(year));
        const span = years.length > 1 ? `${years[0]}–${years[years.length - 1]}` : String(years[0]);

        this.yearsTarget.querySelectorAll('button').forEach((chip) => this.press(chip, this.chosen.has(Number(chip.dataset.year))));
        this.modeTargets.forEach((button) => this.press(button, button.dataset.statisticsModeParam === this.mode));
        this.granularityTargets.forEach((button) => this.press(button, button.dataset.statisticsGranularityParam === this.granularity));

        this.renderTiles(years, span);
        this.renderMainChart(years, span);
        this.renderYearlyBars(years);
        this.renderTable(years);
        this.renderClients(years);
    }

    press(button, pressed) {
        button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        button.classList.toggle('active', pressed);
    }

    renderTiles(years, span) {
        const labels = this.labelsValue;
        const totals = years.map((year) => sum(this.dataValue.revenue[year]));
        // A year still under way would drag averages and growth down, so they use finished years when there are any.
        const finished = years.filter((year) => year < this.currentYear);
        const basis = finished.length > 0 ? finished : years;
        const basisTotals = basis.map((year) => sum(this.dataValue.revenue[year]));
        const basisSpan = basis.length > 1 ? `${basis[0]}–${basis[basis.length - 1]}` : String(basis[0]);

        let best = null;
        const names = this.periodNames();
        years.forEach((year) => this.periods('revenue', year).forEach((amount, index) => {
            if (best === null || amount > best.amount) {
                best = { amount, name: `${names[index]} ${year}` };
            }
        }));

        const first = basisTotals[0];
        const last = basisTotals[basisTotals.length - 1];
        const growth = basis.length > 1 && first > 0 && last > 0
            ? (last / first) ** (1 / (basis[basis.length - 1] - basis[0])) - 1
            : null;

        const tiles = [
            [`${labels.revenue} ${span}`, money.format(sum(totals)), years.includes(this.currentYear) ? labels.yearToDate.replace('%year%', this.currentYear) : ''],
            [labels.averagePerYear, money.format(sum(basisTotals) / basis.length), basisSpan],
            [labels.growthPerYear, growth === null ? '–' : this.percent.format(growth), growth === null ? labels.growthNeedsYears : basisSpan],
            [this.granularity === 'month' ? labels.bestMonth : labels.bestQuarter, money.format(best.amount), best.name],
        ];
        tiles.forEach(([label, value, note], index) => {
            this.tileLabelTargets[index].textContent = label;
            this.tileValueTargets[index].textContent = value;
            this.tileNoteTargets[index].textContent = note;
        });
    }

    renderMainChart(years, span) {
        const labels = this.labelsValue;
        const names = this.periodNames();
        let series;
        let ticks;
        let pointLabels;

        if (this.mode === 'compare') {
            const latest = years[years.length - 1];
            let dash = 0;
            series = [...years].reverse().map((year) => ({
                name: String(year),
                values: this.periods('revenue', year),
                className: year === latest ? 'stat-series-1' : 'stat-series-context',
                dash: year === latest ? null : DASHES[dash++ % DASHES.length],
            }));
            pointLabels = names;
            const every = this.granularity === 'month' && this.chartTarget.parentElement.clientWidth < 520 ? 2 : 1;
            ticks = names.map((name, index) => (index % every === 0 ? name : null));
            this.titleTarget.textContent = labels.compareTitle;
        } else {
            const values = years.flatMap((year) => this.periods('revenue', year));
            const window = names.length;
            const rolling = values.map((_, index) => (index < window - 1 ? null : sum(values.slice(index - window + 1, index + 1)) / window));
            series = [
                { name: this.granularity === 'month' ? labels.monthlyRevenue : labels.quarterlyRevenue, values, className: 'stat-series-1', dash: null, area: true },
                { name: labels.rollingAverage, values: rolling, className: 'stat-series-2', dash: '12 6' },
            ];
            pointLabels = years.flatMap((year) => names.map((name) => `${name} ${year}`));
            ticks = years.flatMap((year) => names.map((_, index) => (index === 0 ? String(year) : null)));
            this.titleTarget.textContent = `${labels.timelineTitle} ${span}`;
        }

        this.legendTarget.replaceChildren(...series.map((item) => this.legendItem(item)));
        this.drawLines(series, ticks, pointLabels);
    }

    legendItem(item) {
        const entry = html('span', 'stat-legend-item');
        const swatch = svg('svg', { width: 22, height: 8, 'aria-hidden': 'true' });
        const line = svg('line', { x1: 0, y1: 4, x2: 22, y2: 4, class: `stat-line ${item.className}` });
        if (item.dash) {
            line.setAttribute('stroke-dasharray', item.dash);
        }
        swatch.append(line);
        entry.append(swatch, document.createTextNode(item.name));

        return entry;
    }

    drawLines(series, ticks, pointLabels) {
        const chart = this.chartTarget;
        const width = Math.max(320, chart.parentElement.clientWidth);
        const inner = { width: width - MARGIN.left - MARGIN.right, height: CHART_HEIGHT - MARGIN.top - MARGIN.bottom };
        const all = series.flatMap((item) => item.values.filter((value) => value !== null));
        const scale = niceScale(Math.min(...all), Math.max(...all));
        const count = pointLabels.length;
        const x = (index) => MARGIN.left + (count === 1 ? inner.width / 2 : (inner.width * index) / (count - 1));
        const y = (value) => MARGIN.top + inner.height * (1 - (value - scale.min) / (scale.max - scale.min));

        chart.setAttribute('viewBox', `0 0 ${width} ${CHART_HEIGHT}`);
        chart.setAttribute('width', width);
        chart.setAttribute('height', CHART_HEIGHT);
        chart.replaceChildren();

        scale.ticks.forEach((tick) => {
            chart.append(
                svg('line', { x1: MARGIN.left, x2: width - MARGIN.right, y1: y(tick), y2: y(tick), class: tick === 0 ? 'stat-axis' : 'stat-grid' }),
                svg('text', { x: MARGIN.left - 8, y: y(tick) + 4, 'text-anchor': 'end', class: 'stat-tick' }, this.compact.format(tick)),
            );
        });
        ticks.forEach((tick, index) => {
            if (tick !== null) {
                chart.append(svg('text', { x: x(index), y: CHART_HEIGHT - 8, 'text-anchor': 'middle', class: 'stat-tick' }, tick));
            }
        });

        // Context lines first, so the highlighted series is drawn on top.
        [...series].reverse().forEach((item) => {
            const path = item.values
                .map((value, index) => (value === null ? null : `${index === 0 || item.values[index - 1] === null ? 'M' : 'L'}${x(index).toFixed(1)} ${y(value).toFixed(1)}`))
                .filter((segment) => segment !== null)
                .join(' ');
            if (item.area) {
                const lastIndex = item.values.length - 1;
                chart.append(svg('path', { d: `${path} L${x(lastIndex).toFixed(1)} ${y(0).toFixed(1)} L${x(0).toFixed(1)} ${y(0).toFixed(1)} Z`, class: `stat-area ${item.className}` }));
            }
            const line = svg('path', { d: path, class: `stat-line ${item.className}` });
            if (item.dash) {
                line.setAttribute('stroke-dasharray', item.dash);
            }
            chart.append(line);
        });

        const crosshair = svg('line', { y1: MARGIN.top, y2: MARGIN.top + inner.height, class: 'stat-crosshair', visibility: 'hidden' });
        const hit = svg('rect', { x: MARGIN.left, y: MARGIN.top, width: inner.width, height: inner.height, fill: 'transparent' });
        chart.append(crosshair, hit);
        hit.addEventListener('pointermove', (event) => {
            const box = chart.getBoundingClientRect();
            const position = ((event.clientX - box.left) / box.width) * width;
            const index = Math.max(0, Math.min(count - 1, Math.round(((position - MARGIN.left) / inner.width) * (count - 1))));
            crosshair.setAttribute('x1', x(index));
            crosshair.setAttribute('x2', x(index));
            crosshair.setAttribute('visibility', 'visible');
            this.showTooltip(pointLabels[index], series, index, x(index), width);
        });
        hit.addEventListener('pointerleave', () => {
            crosshair.setAttribute('visibility', 'hidden');
            this.tooltipTarget.hidden = true;
        });
    }

    showTooltip(heading, series, index, position, width) {
        const tooltip = this.tooltipTarget;
        const rows = series
            .filter((item) => item.values[index] !== null)
            .map((item) => {
                const row = html('div', 'stat-tooltip-row');
                row.append(html('span', '', item.name), html('strong', '', money.format(item.values[index])));

                return row;
            });
        tooltip.replaceChildren(html('div', 'stat-tooltip-heading', heading), ...rows);
        tooltip.hidden = false;
        const left = position > width / 2;
        tooltip.style.left = left ? '' : `${position + 12}px`;
        tooltip.style.right = left ? `${width - position + 12}px` : '';
    }

    renderYearlyBars(years) {
        const chart = this.barsTarget;
        const width = Math.max(320, chart.parentElement.clientWidth);
        const inner = { width: width - MARGIN.left - MARGIN.right, height: CHART_HEIGHT - MARGIN.top - MARGIN.bottom };
        const labels = this.labelsValue;
        const rows = years.map((year) => {
            const revenue = sum(this.dataValue.revenue[year]);
            const expenses = sum(this.dataValue.expenses[year]);

            return { year, values: [revenue, expenses, revenue - expenses] };
        });
        const all = rows.flatMap((row) => row.values);
        const scale = niceScale(Math.min(...all), Math.max(...all));
        const y = (value) => MARGIN.top + inner.height * (1 - (value - scale.min) / (scale.max - scale.min));
        const band = inner.width / rows.length;
        const bar = Math.min(24, (band * 0.7) / 3 - 2);
        const names = [labels.revenue, labels.expenses, labels.result];

        chart.setAttribute('viewBox', `0 0 ${width} ${CHART_HEIGHT}`);
        chart.setAttribute('width', width);
        chart.setAttribute('height', CHART_HEIGHT);
        chart.replaceChildren();
        scale.ticks.forEach((tick) => {
            chart.append(
                svg('line', { x1: MARGIN.left, x2: width - MARGIN.right, y1: y(tick), y2: y(tick), class: tick === 0 ? 'stat-axis' : 'stat-grid' }),
                svg('text', { x: MARGIN.left - 8, y: y(tick) + 4, 'text-anchor': 'end', class: 'stat-tick' }, this.compact.format(tick)),
            );
        });
        rows.forEach((row, rowIndex) => {
            const center = MARGIN.left + band * (rowIndex + 0.5);
            row.values.forEach((value, index) => {
                const top = Math.min(y(value), y(0));
                const rect = svg('rect', {
                    x: center + (index - 1.5) * (bar + 2) + 1,
                    y: top,
                    width: bar,
                    height: Math.max(1, Math.abs(y(value) - y(0))),
                    rx: 2,
                    class: `stat-bar stat-series-${index + 1}`,
                });
                rect.append(svg('title', {}, `${names[index]} ${row.year}: ${money.format(value)}`));
                chart.append(rect);
            });
            chart.append(svg('text', { x: center, y: CHART_HEIGHT - 8, 'text-anchor': 'middle', class: 'stat-tick' }, String(row.year)));
        });
    }

    renderTable(years) {
        const rows = years.map((year) => {
            const revenue = sum(this.dataValue.revenue[year]);
            const expenses = sum(this.dataValue.expenses[year]);
            const row = html('tr');
            row.append(
                html('th', '', String(year)),
                html('td', 'number', money.format(revenue)),
                html('td', 'number', money.format(expenses)),
                html('td', 'number', money.format(revenue - expenses)),
            );
            row.firstChild.scope = 'row';

            return row;
        });
        this.tableTarget.replaceChildren(...rows);
    }

    renderClients(years) {
        const labels = this.labelsValue;
        const totals = new Map();
        years.forEach((year) => (this.dataValue.clients[year] ?? []).forEach((client) => {
            totals.set(client.name, (totals.get(client.name) ?? 0) + client.total);
        }));
        const ranked = [...totals.entries()].sort((a, b) => b[1] - a[1]);
        const total = sum(ranked.map(([, amount]) => amount));
        if (ranked.length === 0 || total <= 0) {
            this.clientsTarget.replaceChildren(html('p', 'text-muted small mb-0', labels.noInvoices));
            this.clientsNoteTarget.textContent = '';

            return;
        }
        const shown = ranked.slice(0, 5);
        const rest = sum(ranked.slice(5).map(([, amount]) => amount));
        if (rest > 0) {
            shown.push([labels.others.replace('%count%', ranked.length - 5), rest]);
        }
        const largest = Math.max(...shown.map(([, amount]) => amount));

        this.clientsNoteTarget.textContent = labels.largestClient.replace('%share%', this.percent.format(ranked[0][1] / total));
        this.clientsTarget.replaceChildren(...shown.map(([name, amount]) => {
            const row = html('div', 'stat-client');
            const track = html('div', 'stat-client-track');
            const fill = html('div', 'stat-client-fill');
            fill.style.width = `${Math.max(1, (amount / largest) * 100)}%`;
            track.append(fill);
            row.append(
                html('span', 'stat-client-name', name),
                track,
                html('span', 'stat-client-amount', `${money.format(amount)} · ${this.percent.format(amount / total)}`),
            );

            return row;
        }));
    }
}
