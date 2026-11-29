import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createSSRApp, h } from 'vue'
import { renderToString } from '@vue/server-renderer'
import Foundation from './Foundation.vue'
import type { SharedProps } from '../types/generated'

vi.mock('@inertiajs/vue3', () => ({ Head: { render: () => null } }))

const props = (locale: 'sk' | 'en'): SharedProps => ({
    locale,
    shell: {
        title: 'ASPEKT',
        status: locale === 'sk' ? 'Slovenský základ' : 'English foundation',
        description: locale === 'sk' ? 'Slovenský popis' : 'English description',
        skip: locale === 'sk' ? 'Preskočiť na obsah' : 'Skip to content',
        language: locale === 'sk' ? 'Jazyk' : 'Language',
    },
})

describe('foundation shell', () => {
    it('has one main landmark, operative skip destination and language controls', () => {
        const wrapper = mount(Foundation, { props: props('sk') })
        expect(wrapper.findAll('main')).toHaveLength(1)
        expect(wrapper.html()).toContain('<h1>Slovenský základ</h1>')
        expect(wrapper.get('a[href="#main"]').text()).toBe('Preskočiť na obsah')
        expect(wrapper.get('main').attributes('id')).toBe('main')
        expect(wrapper.get('a[lang="sk"]').attributes('aria-current')).toBe('true')
        expect(wrapper.findAll('a').map((a) => a.attributes('href'))).toEqual(['#main', '/language/sk', '/language/en'])
    })

    it('isolates concurrent and repeated server renders in one process', async () => {
        const render = (locale: 'sk' | 'en') => renderToString(createSSRApp({ render: () => h(Foundation, props(locale)) }))
        const [sk, en, skAgain] = await Promise.all([render('sk'), render('en'), render('sk')])
        expect(sk).toContain('Slovenský základ')
        expect(sk).not.toContain('English foundation')
        expect(en).toContain('English foundation')
        expect(en).not.toContain('Slovenský základ')
        expect(skAgain).toBe(sk)
    })
})
