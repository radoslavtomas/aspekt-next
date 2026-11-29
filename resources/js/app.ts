import { createInertiaApp } from '@inertiajs/vue3'
import { createApp, createSSRApp, h } from 'vue'
import { resolvePage } from './pages'

void createInertiaApp({
    resolve: resolvePage,
    setup({ el, App, props, plugin }) {
        const factory = el.hasChildNodes() ? createSSRApp : createApp
        factory({ render: () => h(App, props) }).use(plugin).mount(el)
    },
})
