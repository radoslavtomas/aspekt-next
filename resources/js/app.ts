import { createInertiaApp } from '@inertiajs/vue3'
import { createApp, createSSRApp, h, onMounted } from 'vue'
import { resolvePage } from './pages'

void createInertiaApp({
    resolve: resolvePage,
    setup({ el, App, props, plugin }) {
        const factory = el.hasChildNodes() ? createSSRApp : createApp
        factory({
            setup() {
                onMounted(() => { el.dataset.hydrated = 'true' })
                return () => h(App, props)
            },
        }).use(plugin).mount(el)
    },
})
