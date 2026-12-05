import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { ZiggyVue } from '../../vendor/tightenco/ziggy'; // standard relative path or from ziggy-js package

// Nombre de la institución (white label): sale de los datos (Emisor) vía la carga inicial de la
// página (script[data-page]); sin emisor o en demo sin marca, el nombre del producto (config/brand.php).
function institutionName() {
    try {
        const props = JSON.parse(document.querySelector('script[data-page="app"]')?.textContent ?? '{}')?.props ?? {};
        return props.settings?.institution_name || props.brand?.product || '';
    } catch {
        return '';
    }
}

// UI: Tailwind v4 + shadcn-vue (Reka UI) + Lucide. Sin Vuetify/Material (reskin completo).
createInertiaApp({
    title: (title) => (title ? `${title} - ${institutionName()}` : institutionName()),
    resolve: (name) => resolvePageComponent(`./Pages/${name}.vue`, import.meta.glob('./Pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        return createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(ZiggyVue)
            .mount(el);
    },
    progress: {
        color: '#1d4ed8', // Azul primario (token --primary)
    },
});
