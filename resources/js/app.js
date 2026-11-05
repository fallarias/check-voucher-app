import '../css/app.css';
import './bootstrap';
import 'vuetify/styles';
import '@mdi/font/css/materialdesignicons.css'; // only if you installed @mdi/font

import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createApp, h } from 'vue';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { createVuetify } from 'vuetify';
import * as components from 'vuetify/components';
import * as directives from 'vuetify/directives';

const appName = import.meta.env.VITE_APP_NAME || 'Check Voucher System';

const vuetify = createVuetify({
    components,
    directives,
    // the old chevron (a plain down arrow) instead of Vuetify's small triangle
    defaults: {
        VSelect: { menuIcon: 'mdi-chevron-down' },
        VCombobox: { menuIcon: 'mdi-chevron-down' },
    },
    theme: {
        defaultTheme: 'light',
        themes: {
            light: {
                dark: false,
                colors: {
                    primary: '#14274e',
                    secondary: '#d4a53a',
                    error: '#b42318',
                    success: '#23805a',
                    waiting: '#c27a12',
                    received: '#2563b8',
                    advise: '#6b4fbb',
                },
            },
        },
    },
});

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(vuetify)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#4B5563',
    },
});
