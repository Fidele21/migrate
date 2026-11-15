/**
 * How money and dates are written on this desk.
 *
 * One module, because the same figure appears in a stat card, a bar
 * label, a tooltip and an axis tick, and four separate formatters is
 * four chances for the axis to say 2M while the tooltip says
 * 2,400,000 and nobody can tell whether they are the same number.
 */

/** Full francs, grouped: 2,400,000. What a figure is actually worth. */
export const money = (n) =>
    new Intl.NumberFormat('en-US', { maximumFractionDigits: 0 }).format(Number(n) || 0);

/**
 * Short enough to sit at a bar's tip or under an axis tick without
 * colliding with its neighbour: 2.4M, 900k, 0.
 *
 * Never used where the exact figure matters - the tooltip and the
 * stat cards always carry money() in full.
 */
export const short = (n) => {
    const v = Number(n) || 0;

    if (Math.abs(v) >= 1_000_000) return `${Math.round(v / 100_000) / 10}M`;
    if (Math.abs(v) >= 1_000) return `${Math.round(v / 1_000)}k`;

    return String(Math.round(v));
};

/** A percentage as the register writes it, to two places. */
export const pct = (n) => `${(Number(n) || 0).toFixed(2)}%`;

/** A whole percentage, for a share worked out in the browser. */
export const share = (part, whole) =>
    whole > 0 ? `${Math.round((100 * part) / whole)}%` : '—';

export const plural = (n, one, many = null) =>
    Number(n) === 1 ? one : many ?? `${one}s`;

export function useFormat() {
    return { money, short, pct, share, plural };
}
