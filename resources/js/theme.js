import { definePreset } from '@primevue/themes';
import Aura from '@primevue/themes/aura';

/**
 * One accent, and greys.
 *
 * The first cut of this dashboard wore the whole coat of arms - blue,
 * green, gold, plus an amber-to-red ramp - and every colour was
 * individually defensible and collectively noise. An admin screen
 * reads as designed when nearly everything is quiet and the one
 * accent means "ours": white cards, hairline slate borders, slate
 * text, and the City's blue doing all the identity work. Green and
 * red survive only as small status marks - a badge, a late date -
 * never as a surface.
 */
const blue = {
    50:  '#EFF7FC',
    100: '#D8ECF7',
    200: '#B2D9EE',
    300: '#7FC0E2',
    400: '#45A5D4',
    500: '#1C87BC',   // the mark's blue, deepened to carry text and fills
    600: '#156E9D',
    700: '#10577E',
    800: '#0C4260',
    900: '#082E44',
    950: '#051D2C',
};

export const CityOfKigali = definePreset(Aura, {
    semantic: {
        primary: blue,

        colorScheme: {
            light: {
                primary: {
                    color: blue[500],
                    contrastColor: '#FFFFFF',
                    hoverColor: blue[600],
                    activeColor: blue[700],
                },
                highlight: {
                    background: blue[50],
                    focusBackground: blue[100],
                    color: blue[700],
                    focusColor: blue[800],
                },
                surface: {
                    0:   '#FFFFFF',
                    50:  '#F8FAFC',
                    100: '#F1F5F9',
                    200: '#E2E8F0',
                    300: '#CBD5E1',
                    400: '#94A3B8',
                    500: '#64748B',
                    600: '#475569',
                    700: '#334155',
                    800: '#1E293B',
                    900: '#0F172A',
                    950: '#020617',
                },
                formField: {
                    background: '#FFFFFF',
                    borderColor: '#E2E8F0',
                    hoverBorderColor: blue[300],
                    focusBorderColor: blue[500],
                },
                text: {
                    color: '#1E293B',
                    mutedColor: '#64748B',
                },
                content: {
                    background: '#FFFFFF',
                    borderColor: '#E2E8F0',
                },
            },
        },
    },

    components: {
        card: {
            root: { borderRadius: '14px', shadow: 'none' },
            body: { padding: '1.1rem 1.25rem' },
        },
        button: {
            root: { borderRadius: '10px' },
        },
        selectbutton: {
            root: { borderRadius: '10px' },
        },
        datatable: {
            headerCell: {
                background: '#F8FAFC',
                color: '#64748B',
                fontWeight: '600',
            },
            bodyCell: { borderColor: '#F1F5F9' },
        },
        inputtext: {
            root: { borderRadius: '10px' },
        },
    },
});

/**
 * Chart colours. Two series colours on the whole page:
 *
 *   collected - the brand blue. Money in is the thing we own.
 *   unpaid    - slate-300. The remainder is context, not a rival
 *               series, and grey against blue is legible to every
 *               kind of colour vision without a legend doing the work.
 *
 * Red appears only as text and tiny marks (a late date, the stalest
 * band), green only as a badge tint. Neither is ever a chart surface
 * larger than one bar.
 *
 * The arrears ramp is the one gradient: a single blue, light to dark,
 * monotonic - age is ordinal and one hue darkening says so. "Not yet
 * due" is grey because it is not an arrear at all.
 */
export const TOKENS = {
    primary:   '#1C87BC',
    collected: '#1C87BC',
    unpaid:    '#CBD5E1',
    waiting:   '#1C87BC',
    stale:     '#D92D20',
    overdue:   '#D92D20',

    good:      '#12925C',
    bad:       '#D92D20',

    ink:       '#1E293B',
    muted:     '#64748B',
    grid:      '#F1F5F9',
    line:      '#E2E8F0',
    empty:     '#E2E8F0',
    track:     '#EEF2F6',

    age: {
        calm:  '#CBD5E1',
        warn:  '#B2D9EE',
        hot:   '#7FC0E2',
        bad:   '#2E96C8',
        worst: '#10577E',
    },
};
