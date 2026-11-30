// Locale and time zone for dates and numbers shown in the interface.
// Arabic keeps the Iraqi month names (كانون الثاني…) the app has always shown;
// any other language uses the browser's own conventions for it.

export function uiLocale() {
    const lang = document.documentElement.lang || 'en';
    return lang === 'ar' ? 'ar-IQ' : lang;
}

// The installation's local time zone (config filenest.timezone), set by app.js.
export function appTz() {
    return document.documentElement.dataset.tz || undefined;
}
