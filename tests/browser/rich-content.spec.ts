import { test, expect, type BrowserContext, type Page } from '@playwright/test'
import AxeBuilder from '@axe-core/playwright'

declare global {
    interface Window {
        assurancePayloadExecuted?: number
        assuranceScriptCanary?: number
        assuranceEventCanary?: number
        initialAssuranceRich?: Element
        Livewire: {
            find(id: string): {
                $set(path: string, value: unknown, live?: boolean): void
                $call(method: string): Promise<unknown>
            }
        }
    }
}

async function readyEditor(page: Page): Promise<void> {
    await expect.poll(() => page.locator('.ProseMirror[contenteditable="true"]').evaluate((element) => Reflect.has(element, 'pmViewDesc'))).toBe(true)
}

const base = 'http://127.0.0.1:8765'
const editorUrl = '/_assurance/rich-content/editor'
const renderUrl = '/_assurance/rich-content/render'

async function observeNetwork(context: BrowserContext): Promise<string[]> {
    const thirdParty: string[] = []
    context.on('request', (request) => {
        if (new URL(request.url()).origin !== base) thirdParty.push(request.url())
    })
    await context.route('**/*', async (route) => {
        if (new URL(route.request().url()).origin !== base) return route.abort()
        return route.continue()
    })
    return thirdParty
}

async function assertInert(page: Page, selector = '#assurance-rich'): Promise<void> {
    const content = page.locator(selector)
    await expect(content.locator('script, iframe, object, embed, svg, math, form, input, img, video, audio, source')).toHaveCount(0)
    expect(await content.evaluate((element) => [...element.querySelectorAll('*')].flatMap((node) =>
        [...node.attributes].filter((attribute) => /^on/i.test(attribute.name)
            || ['srcdoc', 'srcset', 'ping', 'formaction'].includes(attribute.name)).map((attribute) => attribute.name),
    ))).toEqual([])
    expect(await page.evaluate(() => window.assurancePayloadExecuted)).toBeUndefined()
}

async function save(page: Page, revision: number): Promise<void> {
    const [response] = await Promise.all([
        page.waitForResponse((response) => response.request().method() === 'POST' && response.url().includes('/update')),
        page.getByRole('button', { name: 'Save synthetic', exact: true }).click(),
    ])
    expect(response.ok(), response.ok() ? 'Real Livewire save' : await response.text()).toBe(true)
    await expect(page.getByRole('status')).toHaveText(`Saved revision ${revision}`)
}

test('old hostile persistence is inert in real SSR without JS and after hydration with retained DOM', async ({ browser }) => {
    const noJs = await browser.newContext({ javaScriptEnabled: false })
    const hydrated = await browser.newContext()
    const noJsRemote = await observeNetwork(noJs)
    const hydratedRemote = await observeNetwork(hydrated)
    try {
        const before = await noJs.newPage()
        const response = await before.goto(`${renderUrl}?case=hostile`)
        expect(response?.headers()['content-security-policy']).toBeUndefined()
        await expect(before.getByRole('heading', { name: 'Synthetic chapter' })).toBeVisible()
        await expect(before.locator('#app')).not.toHaveAttribute('data-hydrated', 'true')
        await expect(before.locator('#assurance-rich strong')).toHaveText('retained bold')
        await assertInert(before)
        const after = await hydrated.newPage()
        await after.addInitScript(() => {
            const observer = new MutationObserver(() => {
                const rich = document.getElementById('assurance-rich')
                if (rich) {
                    window.initialAssuranceRich = rich
                    observer.disconnect()
                }
            })
            observer.observe(document, { subtree: true, childList: true })
        })
        const errors: string[] = []
        after.on('pageerror', (error) => errors.push(error.message))
        after.on('console', (message) => {
            if (/hydration|mismatch/i.test(message.text())) errors.push(message.text())
        })
        await after.goto(`${renderUrl}?case=hostile`)
        await expect(after.locator('#app')).toHaveAttribute('data-hydrated', 'true')
        expect(await after.evaluate(() => document.getElementById('assurance-rich') === window.initialAssuranceRich)).toBe(true)
        await assertInert(after)
        await expect(after.locator('#assurance-rich [data-rc-embed]')).toHaveCount(2)
        await expect(after.getByRole('link', { name: 'Video on YouTube' })).toHaveAttribute('href', 'https://www.youtube.com/watch?v=abcdefghijk')
        expect(errors).toEqual([])
        expect(noJsRemote).toEqual([])
        expect(hydratedRemote).toEqual([])
    } finally {
        await noJs.close()
        await hydrated.close()
    }
})

test('mutation corpus remains inert after PHP SSR and real Chromium reparsing with and without JavaScript', async ({ browser }) => {
    for (const payload of ['math', 'noscript', 'table', 'css', 'embed', 'storage']) {
        for (const javaScriptEnabled of [false, true]) {
            const context = await browser.newContext({ javaScriptEnabled })
            const remote = await observeNetwork(context)
            try {
                const page = await context.newPage()
                await page.goto(`${renderUrl}?case=mutation-${payload}`)
                await expect(page.locator('#assurance-rich')).toContainText('Independent mutation survivor')
                if (javaScriptEnabled) await expect(page.locator('#app')).toHaveAttribute('data-hydrated', 'true')
                await assertInert(page)
                if (payload === 'embed') {
                    await expect(page.locator('#assurance-rich a[href]')).toHaveCount(1)
                    await expect(page.locator('#assurance-rich a[href]')).toHaveAttribute('href', 'https://www.youtube.com/watch?v=abcdefghijk')
                } else {
                    await expect(page.locator('#assurance-rich a[href]')).toHaveCount(0)
                }
                expect(remote).toEqual([])
            } finally {
                await context.close()
            }
        }
    }
})

test('execution negative control proves script and handler canaries are not hidden by CSP', async ({ page, context }) => {
    const remote = await observeNetwork(context)
    await page.goto('/_assurance/rich-content/csp-control')
    expect(await page.evaluate(() => window.assuranceScriptCanary)).toBe(1)
    await page.getByRole('button', { name: 'Execute synthetic canary' }).click()
    expect(await page.evaluate(() => window.assuranceEventCanary)).toBe(1)
    expect(remote).toEqual([])
})

test('real Filament editor keyboard edit persists through reload save and real Inertia SSR hydration', async ({ page, context }) => {
    const expectedPre = '\n'.repeat(9) + 'synthetic code'
    const remote = await observeNetwork(context)
    const errors: string[] = []
    page.on('pageerror', (error) => errors.push(error.message))
    await page.goto(editorUrl)
    const editor = page.locator('.ProseMirror[contenteditable="true"]')
    await expect(editor).toBeVisible()
    await readyEditor(page)
    await expect(editor.locator('strong')).toHaveText('retained bold')
    expect(await editor.locator('pre').textContent()).toBe(expectedPre)
    await expect(editor.locator('iframe, img:not(.ProseMirror-separator), script, [src]')).toHaveCount(0)
    await editor.locator('p').filter({ hasText: 'Safe survivor' }).click()
    await page.keyboard.press('End')
    await page.keyboard.type(' Browser keyboard edit')
    await expect(editor).toContainText('Browser keyboard edit')
    await save(page, 1)
    await page.reload()
    await readyEditor(page)
    await expect(editor).toContainText('Browser keyboard edit')
    expect(await editor.locator('pre').textContent()).toBe(expectedPre)
    await page.getByRole('button', { name: 'Reload persisted content' }).click()
    await expect(editor).toContainText('Browser keyboard edit')
    expect(await editor.locator('pre').textContent()).toBe(expectedPre)
    await save(page, 2)
    await page.getByRole('link', { name: 'Render persisted content', exact: true }).click()
    await expect(page.locator('#app')).toHaveAttribute('data-hydrated', 'true')
    await expect(page.locator('#assurance-rich')).toContainText('Browser keyboard edit')
    await expect(page.locator('#assurance-rich strong')).toHaveText('retained bold')
    expect(await page.locator('#assurance-rich pre').textContent()).toBe(expectedPre)
    await expect(page.locator('#assurance-rich table caption')).toHaveText('Synthetic table')
    await expect(page.locator('#assurance-rich thead th[scope="col"]')).toHaveCount(2)
    await expect(page.locator('#assurance-rich tbody td')).toHaveText(['Cell one', 'Cell two'])
    await expect(page.locator('#assurance-rich [data-rc-grid]')).toHaveAttribute('data-rc-layout', 'asymetric-left-thirds')
    await expect(page.locator('#assurance-rich [data-type="taskItem"]')).toHaveCount(2)
    await expect(page.locator('#assurance-rich [data-rc-embed]')).toHaveCount(2)
    await assertInert(page)
    const raw = await (await page.request.get(renderUrl)).text()
    expect(raw).toContain('Browser keyboard edit')
    expect(raw).toContain('<strong>retained bold</strong>')
    expect(errors).toEqual([])
    expect(remote).toEqual([])
})

test('pasted HTML and forged Livewire editor JSON cannot execute or load providers before save or after SSR', async ({ page, context }) => {
    const remote = await observeNetwork(context)
    await page.goto(editorUrl)
    const editor = page.locator('.ProseMirror[contenteditable="true"]')
    await expect(editor).toBeVisible()
    await readyEditor(page)
    await editor.locator('p').filter({ hasText: 'Safe survivor' }).click()
    await page.keyboard.press('End')
    await editor.evaluate((element) => {
        const clipboardData = new DataTransfer()
        clipboardData.setData('text/html', '<img src="https://attacker.invalid/paste" onerror="window.assurancePayloadExecuted=1"><iframe src="https://www.youtube.com/embed/abcdefghijk"></iframe><p>Hostile pasted HTML</p>')
        clipboardData.setData('text/plain', 'Synthetic pasted plain text')
        element.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }))
    })
    await expect(editor).toContainText('Synthetic pasted plain text')
    await expect(editor.locator('img:not(.ProseMirror-separator), iframe, script, [src]')).toHaveCount(0)
    await save(page, 1)
    await page.reload()
    await readyEditor(page)
    await expect(editor).toContainText('Synthetic pasted plain text')
    await page.evaluate(async () => {
        const root = document.querySelector('#assurance-editor')
        const id = root?.getAttribute('wire:id')
        if (!id) throw new Error('Missing real Livewire component')
        const wire = window.Livewire.find(id)
        wire.$set('data.body', { type: 'doc', content: [
            { type: 'paragraph', attrs: { onclick: 'window.assurancePayloadExecuted=9', style: 'position:fixed' }, content: [
                { type: 'text', text: 'Forged retained text', marks: [{ type: 'link', attrs: { href: 'javascript:window.assurancePayloadExecuted=10' } }] },
            ] },
            { type: 'paragraph', content: [{ type: 'rcImage', attrs: { 'data-rc-media': 'forged.jpg', 'data-rc-identity': 'files:999', alt: 'Forged unavailable image' } }] },
        ] }, false)
        await wire.$call('save')
    })
    await expect(page.getByRole('status')).toHaveText('Saved revision 2')
    await page.goto(renderUrl)
    await expect(page.locator('#app')).toHaveAttribute('data-hydrated', 'true')
    await expect(page.locator('#assurance-rich')).toContainText('Forged retained text')
    await expect(page.locator('#assurance-rich')).toContainText('Forged unavailable image')
    await expect(page.locator('#assurance-rich a[href]')).toHaveCount(0)
    await assertInert(page)
    expect(remote).toEqual([])
})

test('renderer disclosure keyboard, asymmetric grid, native table reflow and axe work independently of editing', async ({ page, context }) => {
    const remote = await observeNetwork(context)
    await page.goto(renderUrl)
    await expect(page.locator('#app')).toHaveAttribute('data-hydrated', 'true')
    const summary = page.locator('#assurance-rich summary')
    await summary.focus()
    await expect(summary).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page.locator('#assurance-rich details')).toHaveAttribute('open', '')
    await expect(page.getByText('Disclosure content', { exact: true })).toBeVisible()
    await page.keyboard.press('Space')
    await expect(page.locator('#assurance-rich details')).not.toHaveAttribute('open', '')
    const grid = page.locator('#assurance-rich [data-rc-grid]')
    const wide = await grid.evaluate((element) => getComputedStyle(element).gridTemplateColumns.split(' ').map(parseFloat))
    expect(wide).toHaveLength(2)
    expect((wide[0] ?? 0) / (wide[1] ?? 1)).toBeCloseTo(2, 1)
    await page.setViewportSize({ width: 320, height: 800 })
    expect(await grid.evaluate((element) => getComputedStyle(element).gridTemplateColumns.split(' ').length)).toBe(1)
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
    expect(await page.locator('#assurance-rich table').evaluate((element) => getComputedStyle(element).display)).toBe('table')
    await expect(page.getByRole('table', { name: 'Synthetic table' })).toBeVisible()
    await expect(page.getByRole('columnheader')).toHaveCount(2)
    expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([])
    expect(remote).toEqual([])
})

test('two real locale sessions isolate edited content; disclosure keyboard, table reflow and axe remain usable', async ({ browser }) => {
    const sk = await browser.newContext()
    const en = await browser.newContext()
    const skRemote = await observeNetwork(sk)
    const enRemote = await observeNetwork(en)
    try {
        await en.request.get(`${base}/language/en`)
        const skPage = await sk.newPage()
        const enPage = await en.newPage()
        await skPage.goto(editorUrl)
        const editor = skPage.locator('.ProseMirror[contenteditable="true"]')
        await expect(editor).toBeVisible()
        await readyEditor(skPage)
        await editor.locator('p').filter({ hasText: 'Safe survivor' }).click()
        await skPage.keyboard.press('End')
        await skPage.keyboard.type(' Slovak session sentinel')
        await expect(editor).toContainText('Slovak session sentinel')
        await save(skPage, 1)
        await Promise.all([skPage.goto(renderUrl), enPage.goto(renderUrl)])
        await expect(skPage.getByRole('heading', { level: 1 })).toHaveText('Syntetický obsah')
        await expect(enPage.getByRole('heading', { level: 1 })).toHaveText('Synthetic content')
        await expect(skPage.locator('#assurance-rich')).toContainText('Slovak session sentinel')
        await expect(enPage.locator('#assurance-rich')).not.toContainText('Slovak session sentinel')
        await expect(skPage.locator('#assurance-revision')).toHaveText('Saved revision 1')
        await expect(enPage.locator('#assurance-revision')).toHaveText('Saved revision 0')
        await expect(skPage.locator('#assurance-rich .rc-task-state').first()).toHaveText('Dokončená úloha: ')
        await expect(enPage.locator('#assurance-rich .rc-task-state').first()).toHaveText('Completed task: ')
        for (const page of [skPage, enPage]) {
            const summary = page.locator('#assurance-rich summary')
            await summary.focus()
            await expect(summary).toBeFocused()
            await page.keyboard.press('Enter')
            await expect(page.locator('#assurance-rich details')).toHaveAttribute('open', '')
            await expect(page.getByText('Disclosure content', { exact: true })).toBeVisible()
            await page.keyboard.press('Space')
            await expect(page.locator('#assurance-rich details')).not.toHaveAttribute('open', '')
            await page.setViewportSize({ width: 320, height: 800 })
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
            await expect(page.locator('#assurance-rich table caption')).toBeVisible()
            expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([])
        }
        expect(skRemote).toEqual([])
        expect(enRemote).toEqual([])
    } finally {
        await sk.close()
        await en.close()
    }
})
