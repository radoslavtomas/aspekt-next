import type { DefineComponent } from 'vue'

export async function resolvePage(name: string): Promise<DefineComponent> {
    const pages = import.meta.glob<{ default: DefineComponent }>('./pages/**/*.vue')
    const load = pages[`./pages/${name}.vue`]
    if (!load) throw new Error('Unknown page component')
    return (await load()).default
}
