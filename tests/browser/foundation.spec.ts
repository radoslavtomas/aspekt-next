import { test, expect } from '@playwright/test'
import AxeBuilder from '@axe-core/playwright'

test.beforeEach(async ({ context }) => {
    await context.route('**/*', async (route) => {
        if (new URL(route.request().url()).origin !== 'http://127.0.0.1:8765') return route.abort()
        return route.continue()
    })
})

test('real SSR HTML and two locale sessions remain isolated', async ({ browser }) => {
    const sk = await browser.newContext()
    const en = await browser.newContext()
    try {
        await en.request.get('http://127.0.0.1:8765/language/en')
        const [skResponse, enResponse] = await Promise.all([
            sk.request.get('http://127.0.0.1:8765/'),
            en.request.get('http://127.0.0.1:8765/'),
        ])
        expect(await skResponse.text()).toMatch(/<h1[^>]*>Základ pripravovanej stránky<\/h1>/)
        expect(await enResponse.text()).toMatch(/<h1[^>]*>Foundation preview<\/h1>/)
        expect(await enResponse.text()).toContain('<html lang="en">')
        expect(await (await sk.request.get('http://127.0.0.1:8765/')).text()).not.toMatch(/<h1[^>]*>Foundation preview/)
    } finally {
        await sk.close()
        await en.close()
    }
})

test('minimal shell hydrates, switches language and has no axe violations', async ({ page }) => {
    const errors: string[] = []
    page.on('pageerror', (error) => errors.push(error.message))
    page.on('console', (message) => {
        if (/hydration/i.test(message.text())) errors.push(message.text())
    })
    await page.goto('/')
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Základ pripravovanej stránky')
    await page.getByRole('link', { name: 'English', exact: true }).click()
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Foundation preview')
    await expect(page.locator('html')).toHaveAttribute('lang', 'en')
    expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([])
    expect(errors).toEqual([])
})

test('staff login is private, labeled and has no public registration', async ({ page }) => {
    const response = await page.goto('/admin/login')
    expect(response?.headers()['cache-control']).toContain('no-store')
    await expect(page.getByLabel('Email address')).toBeVisible()
    await expect(page.getByLabel('Password', { exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Sign in' })).toBeVisible()
    expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([])
    expect((await page.request.get('/register')).status()).toBe(404)
})
