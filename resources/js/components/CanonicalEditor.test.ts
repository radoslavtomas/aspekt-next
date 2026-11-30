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
})
