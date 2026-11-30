import type { DefineComponent } from 'vue'

export async function resolvePage(name: string): Promise<DefineComponent> {
    if (import.meta.env.MODE === 'browser-assurance' && name === '__Assurance/RichContent') {
        const fixtures = import.meta.glob<{ default: DefineComponent }>('../../tests/browser/Fixtures/RichContentFixture.vue')
        const loadFixture = fixtures['../../tests/browser/Fixtures/RichContentFixture.vue']
        if (!loadFixture) throw new Error('Unknown assurance fixture')
        return (await loadFixture()).default
    }
    const pages = import.meta.glob<{ default: DefineComponent }>('./pages/**/*.vue')
    const load = pages[`./pages/${name}.vue`]
    if (!load) throw new Error('Unknown page component')
    return (await load()).default
}
