import { readFile } from 'node:fs/promises'
import { describe, expect, it } from 'vitest'

describe('admin-only canonical extension', () => {
    it('contains no network-loading markup or provider/client HTML transformation', async () => {
        const source = await readFile('public/js/filament/rich-content/canonical.js', 'utf8')
        expect(source).not.toMatch(/innerHTML|outerHTML|eval\(|new Function|fetch\(|XMLHttpRequest|createElement\(['"]iframe/)
        expect(source).toContain('handleDOMEvents')
        expect(source).toContain("clipboardData?.getData('text/plain')")
        expect(source).toContain("name: 'image'")
        expect(source).toContain("name: 'customBlock'")
    })

    it('keeps the reference asymmetric direction and native table semantics', async () => {
        const css = await readFile('resources/css/rich-content.css', 'utf8')
        expect(css).toContain('[data-rc-layout="asymetric-left-thirds"] { grid-template-columns: minmax(0,2fr) minmax(0,1fr); }')
        expect(css).toContain('[data-rc-layout="asymetric-right-thirds"] { grid-template-columns: minmax(0,1fr) minmax(0,2fr); }')
        expect(css).toContain('[data-rc-layout="asymetric-left-fourths"] { grid-template-columns: minmax(0,3fr) minmax(0,1fr); }')
        expect(css).toContain('[data-rc-layout="asymetric-right-fourths"] { grid-template-columns: minmax(0,1fr) minmax(0,3fr); }')
        expect(css).not.toMatch(/\.rc-content table\s*\{[^}]*display:\s*block/)
    })
})
