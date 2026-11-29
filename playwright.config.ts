import { defineConfig, devices } from '@playwright/test'

export default defineConfig({
    testDir: './tests/browser',
    fullyParallel: false,
    use: { baseURL: 'http://127.0.0.1:8765', trace: 'retain-on-failure' },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
    webServer: [
        { command: 'node bootstrap/ssr/ssr.js', url: 'http://127.0.0.1:13714/health', reuseExistingServer: false },
        { command: 'php -S 127.0.0.1:8765 scripts/browser-router.php', url: 'http://127.0.0.1:8765', reuseExistingServer: false },
    ],
})
