import { money, short } from './composables/useFormat';
import { TOKENS } from './theme';

/**
 * The pieces every chart on this desk is built from.
 *
 * Kept together so the four charts cannot drift into four different
 * grammars - one grid colour, one tick format, one way of writing a
 * figure in a tooltip. A reader should be able to learn the first
 * chart and then already know how to read the rest.
 */

/**
 * The figure at the tip of each bar.
 *
 * Chart.js ships no value labels, and the usual answer is a plugin
 * from a CDN. This is twelve lines of canvas, it carries no version
 * to keep in step with Chart.js, and - unlike a tooltip - it survives
 * being projected onto a wall, which is what this dashboard is for.
 *
 * Text wears the page's ink, never the bar's colour: the mark beside
 * it already carries that meaning, and a number in amber reads as a
 * warning rather than as a quantity.
 */
export const barValueLabels = {
    id: 'barValueLabels',
    afterDatasetsDraw(chart) {
        const { ctx } = chart;
        const horizontal = chart.options.indexAxis === 'y';
        const meta = chart.getDatasetMeta(0);

        if (!meta || meta.hidden) return;

        ctx.save();
        ctx.font = '700 11.5px Montserrat, system-ui, sans-serif';
        ctx.textBaseline = 'middle';
        ctx.textAlign = horizontal ? 'left' : 'center';

        meta.data.forEach((bar, i) => {
            const value = chart.data.datasets[0].data[i];

            /* A zero still gets a label - "Nyarugenge 0" is the whole
               point of drawing a district with nothing in it - but in
               the muted ink, so an empty row never reads as a figure
               worth chasing. */
            ctx.fillStyle = value ? TOKENS.ink : TOKENS.muted;

            if (horizontal) ctx.fillText(short(value), bar.x + 8, bar.y);
            else ctx.fillText(short(value), bar.x, bar.y - 8);
        });

        ctx.restore();
    },
};

/** Money in a tooltip is always written in full. */
export const rwf = (n) => `RWF ${money(n)}`;

/** The shared skeleton: no aspect lock, one animation, one grid. */
export const baseOptions = (extra = {}) => ({
    responsive: true,
    maintainAspectRatio: false,
    animation: { duration: 500, easing: 'easeOutQuart' },
    ...extra,
});

/** A value axis: sparse, recessive, and short-formatted. */
export const valueAxis = (opts = {}) => ({
    beginAtZero: true,
    stacked: opts.stacked ?? false,
    border: { display: false },
    grid: { color: TOKENS.grid, drawTicks: false },
    ticks: {
        maxTicksLimit: 5,
        padding: 6,
        color: TOKENS.muted,
        font: { size: 10.5, weight: '600' },
        callback: (v) => short(v),
    },
    ...opts.scale,
});

/** A category axis: no grid at all, the bars are the structure. */
export const categoryAxis = (opts = {}) => ({
    stacked: opts.stacked ?? false,
    border: { display: false },
    grid: { display: false },
    ticks: {
        padding: 4,
        color: TOKENS.ink,
        font: { size: 11.5, weight: '600' },
        autoSkip: false,
        ...opts.ticks,
    },
    ...opts.scale,
});

/** The legend, where there is more than one series to tell apart. */
export const legend = (show = true) => ({
    display: show,
    position: 'bottom',
    labels: {
        boxWidth: 10,
        boxHeight: 10,
        usePointStyle: true,
        pointStyle: 'rectRounded',
        color: TOKENS.ink,
        font: { size: 11.5, weight: '600' },
        padding: 16,
    },
});

/** One tooltip style, so a figure looks the same wherever it is read. */
export const tooltip = (callbacks = {}) => ({
    backgroundColor: '#FFFFFF',
    titleColor: TOKENS.ink,
    bodyColor: TOKENS.ink,
    footerColor: TOKENS.muted,
    borderColor: TOKENS.grid,
    borderWidth: 1,
    padding: 11,
    cornerRadius: 4,
    displayColors: true,
    boxWidth: 9,
    boxHeight: 9,
    usePointStyle: true,
    titleFont: { size: 12, weight: '700', family: 'Montserrat, system-ui, sans-serif' },
    bodyFont: { size: 12, family: 'Montserrat, system-ui, sans-serif' },
    footerFont: { size: 11, weight: '600', family: 'Montserrat, system-ui, sans-serif' },
    callbacks,
});
