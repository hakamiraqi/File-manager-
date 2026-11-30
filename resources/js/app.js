// Fonts are bundled (no CDN) so the offline server looks the same without internet.
import '@fontsource/figtree/400.css';
import '@fontsource/figtree/500.css';
import '@fontsource/figtree/600.css';
import '@fontsource/cairo/400.css';
import '@fontsource/cairo/500.css';
import '@fontsource/cairo/600.css';
import '@fontsource/cairo/700.css';
import '../css/app.css';
import './bootstrap';

import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';

// The site name from the admin settings (meta tag in app.blade.php), never the framework's name.
const appName = () => document.querySelector('meta[name="app-name"]')?.content || import.meta.env.VITE_APP_NAME || 'Masmari';
const RTL_LOCALES = ['ar'];

function applyDirection(page) {
    const locale = page.props.auth?.user?.locale ?? page.props.appSettings?.locale ?? 'en';
    document.documentElement.lang = locale;
    // Local time zone of this installation (lib/locale.js reads it for dates).
    if (page.props.appSettings?.timezone) document.documentElement.dataset.tz = page.props.appSettings.timezone;
    const dir = page.props.appSettings?.locales?.[locale]?.dir;
    document.documentElement.dir = dir ?? (RTL_LOCALES.includes(locale) ? 'rtl' : 'ltr');
}

router.on('success', (event) => applyDirection(event.detail.page));

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName()}` : appName()),
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        applyDirection(props.initialPage);

        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});
