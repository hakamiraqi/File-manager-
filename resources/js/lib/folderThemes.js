// Folder themes (2026-11-28): one per university college, plus a few plain ones.
// Names are English here; the interface shows t('theme.<key>') (lang/*.json).
// The colours follow the usual academic faculty colours (lilac for dentistry, green for
// medicine, purple for law…), not an official palette: each folder can still pick its own colour,
// logo and cover picture on top of a theme.

export const FOLDER_THEMES = [
    { key: 'tu-university', group: 'colleges', name: 'University', primary: '#1e3a8a', secondary: '#ca8a04', icon: 'cap', pattern: 'tablet' },
    { key: 'tu-dentistry', group: 'colleges', name: 'College of Dentistry', primary: '#6d28d9', secondary: '#c4b5fd', icon: 'tooth', pattern: 'dots' },
    { key: 'tu-medicine', group: 'colleges', name: 'College of Medicine', primary: '#15803d', secondary: '#86efac', icon: 'heart', pattern: 'cross' },
    { key: 'tu-pharmacy', group: 'colleges', name: 'College of Pharmacy', primary: '#4d7c0f', secondary: '#d9f99d', icon: 'beaker', pattern: 'hex' },
    { key: 'tu-nursing', group: 'colleges', name: 'College of Nursing', primary: '#c2410c', secondary: '#fed7aa', icon: 'heart', pattern: 'cross' },
    { key: 'tu-veterinary', group: 'colleges', name: 'College of Veterinary Medicine', primary: '#475569', secondary: '#cbd5e1', icon: 'paw', pattern: 'dots' },
    { key: 'tu-engineering', group: 'colleges', name: 'College of Engineering', primary: '#c2410c', secondary: '#fdba74', icon: 'cog', pattern: 'grid' },
    { key: 'tu-petroleum', group: 'colleges', name: 'College of Petroleum and Mining Engineering', primary: '#292524', secondary: '#f59e0b', icon: 'fire', pattern: 'grid' },
    { key: 'tu-science', group: 'colleges', name: 'College of Science', primary: '#a16207', secondary: '#fde047', icon: 'atom', pattern: 'hex' },
    { key: 'tu-computer', group: 'colleges', name: 'College of Computer Science and Mathematics', primary: '#0e7490', secondary: '#67e8f9', icon: 'chip', pattern: 'grid' },
    { key: 'tu-agriculture', group: 'colleges', name: 'College of Agriculture', primary: '#3f6212', secondary: '#facc15', icon: 'leaf', pattern: 'dots' },
    { key: 'tu-edu-pure', group: 'colleges', name: 'College of Education for Pure Sciences', primary: '#0369a1', secondary: '#7dd3fc', icon: 'cap', pattern: 'hex' },
    { key: 'tu-edu-human', group: 'colleges', name: 'College of Education for Humanities', primary: '#1d4ed8', secondary: '#bfdbfe', icon: 'book', pattern: 'tablet' },
    { key: 'tu-edu-women', group: 'colleges', name: 'College of Education for Women', primary: '#be185d', secondary: '#fbcfe8', icon: 'book', pattern: 'dots' },
    { key: 'tu-sports', group: 'colleges', name: 'College of Physical Education and Sport Sciences', primary: '#047857', secondary: '#6ee7b7', icon: 'trophy', pattern: 'grid' },
    { key: 'tu-arts', group: 'colleges', name: 'College of Arts', primary: '#b91c1c', secondary: '#fecaca', icon: 'book', pattern: 'tablet' },
    { key: 'tu-law', group: 'colleges', name: 'College of Law', primary: '#6b21a8', secondary: '#e9d5ff', icon: 'scale', pattern: 'tablet' },
    { key: 'tu-politics', group: 'colleges', name: 'College of Political Science', primary: '#1e40af', secondary: '#fcd34d', icon: 'globe', pattern: 'dots' },
    { key: 'tu-economics', group: 'colleges', name: 'College of Administration and Economics', primary: '#9a3412', secondary: '#fdba74', icon: 'chart', pattern: 'grid' },
    { key: 'tu-islamic', group: 'colleges', name: 'College of Islamic Sciences', primary: '#166534', secondary: '#fde68a', icon: 'moon', pattern: 'star' },
    { key: 'plain-clay', group: 'plain', name: 'Mesopotamian clay', primary: '#9a3412', secondary: '#fcd9b6', icon: 'tablet', pattern: 'tablet' },
    { key: 'plain-night', group: 'plain', name: 'Night', primary: '#0f172a', secondary: '#38bdf8', icon: 'folder', pattern: 'star' },
    { key: 'plain-archive', group: 'plain', name: 'Official archive', primary: '#334155', secondary: '#e2e8f0', icon: 'archive', pattern: 'grid' },
];

export const COLOR_SWATCHES = [
    '#f59e0b', '#ef4444', '#ec4899', '#a855f7', '#6d28d9', '#2563eb', '#0284c7',
    '#0d9488', '#16a34a', '#65a30d', '#ca8a04', '#ea580c', '#78716c', '#334155',
];

export function themeByKey(key) {
    return FOLDER_THEMES.find((t) => t.key === key) ?? null;
}

function hexToRgb(hex) {
    const m = /^#?([0-9a-f]{6})$/i.exec(hex || '');
    if (!m) return null;
    const n = parseInt(m[1], 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

function mix(rgb, target, amount) {
    const c = rgb.map((v, i) => Math.round(v + (target[i] - v) * amount));
    return '#' + c.map((v) => v.toString(16).padStart(2, '0')).join('');
}

/** The --accent-* variables for a colour, so the buttons and links in the folder take it on. */
export function accentVars(hex) {
    const rgb = hexToRgb(hex);
    if (!rgb) return {};
    const white = [255, 255, 255];
    const black = [0, 0, 0];
    return {
        '--accent-50': mix(rgb, white, 0.92),
        '--accent-100': mix(rgb, white, 0.82),
        '--accent-400': mix(rgb, white, 0.3),
        '--accent-500': mix(rgb, white, 0.12),
        '--accent-600': mix(rgb, black, 0),
        '--accent-700': mix(rgb, black, 0.2),
    };
}

/** The colour a folder shows: its own, else its theme's, else none (the default amber). */
export function folderColor(folder) {
    return folder?.color || themeByKey(folder?.theme)?.primary || null;
}
