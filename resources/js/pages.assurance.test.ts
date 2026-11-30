import { describe, expect, it } from 'vitest'
import { resolvePage } from './pages'

describe('production page registry excludes assurance fixtures', () => {
    it('resolves the actual foundation page but rejects fixture and arbitrary names', async () => {
        await expect(resolvePage('Foundation')).resolves.toBeDefined()
        await expect(resolvePage('__Assurance/RichContent')).rejects.toThrow('Unknown page component')
        await expect(resolvePage('../../tests/browser/Fixtures/RichContentFixture')).rejects.toThrow('Unknown page component')
        await expect(resolvePage('UnknownSyntheticPage')).rejects.toThrow('Unknown page component')
    })
})
