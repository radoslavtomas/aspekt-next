import { createInertiaApp } from '@inertiajs/vue3'
import createServer from '@inertiajs/vue3/server'
import { renderToString } from '@vue/server-renderer'
import { createSSRApp, h } from 'vue'
import { resolvePage } from './pages'

// Each invocation creates its own app; never attach user/locale state at module scope.
createServer(
    (page) => createInertiaApp({
        page,
        render: renderToString,
        resolve: resolvePage,
        setup: ({ App, props, plugin }) => createSSRApp({ render: () => h(App, props) }).use(plugin),
    }),
    { host: '127.0.0.1', port: 13714 },
)
