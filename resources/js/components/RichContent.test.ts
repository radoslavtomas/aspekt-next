import { mount } from '@vue/test-utils'
import { createSSRApp } from 'vue'
import { renderToString } from '@vue/server-renderer'
import { describe, expect, it } from 'vitest'
import RichContent from './RichContent.vue'

describe('server-produced RichValue rendering', () => {
    it('renders only supplied server HTML without transforming canonical metadata', () => {
        const wrapper = mount(RichContent, { props: { value: { html: '<p>Safe <strong>synthetic</strong></p>', policy: 'synthetic-policy' } } })
        expect(wrapper.find('.rc-content').exists()).toBe(true)
        expect(wrapper.find('strong').text()).toBe('synthetic')
        expect(wrapper.attributes()).not.toHaveProperty('policy')
    })

    it('preserves null and empty render values without fabricated content', () => {
        expect(mount(RichContent, { props: { value: null } }).text()).toBe('')
        expect(mount(RichContent, { props: { value: { html: '', policy: 'empty' } } }).text()).toBe('')
    })

    it('isolates simultaneous SSR values without module-global content', async () => {
        const output = await Promise.all(['SK synthetic', 'EN synthetic'].map((text) =>
            renderToString(createSSRApp(RichContent, { value: { html: `<p>${text}</p>`, policy: text } })),
        ))
        expect(output[0]).toContain('SK synthetic')
        expect(output[0]).not.toContain('EN synthetic')
        expect(output[1]).toContain('EN synthetic')
        expect(output[1]).not.toContain('SK synthetic')
    })
})
