import assert from 'node:assert/strict'
import { readdir, readFile } from 'node:fs/promises'
import { join } from 'node:path'

// Run after the ordinary npm run build, never after browser-assurance mode.
let checked = 0
async function inspect(directory) {
    const entries = await readdir(directory, { withFileTypes: true })
    assert.ok(entries.length > 0, `Missing built artifacts: ${directory}`)
    for (const entry of entries) {
        const path = join(directory, entry.name)
        if (entry.isDirectory()) {
            await inspect(path)
            continue
        }
        assert.doesNotMatch(entry.name, /RichContentFixture|Assurance/i, path)
        if (!/\.(?:js|json|css)$/.test(entry.name)) continue
        const contents = await readFile(path, 'utf8')
        assert.doesNotMatch(contents, /__Assurance\/RichContent|assurance-rich|Synthetic rich-content assurance|RichContentFixture/, path)
        checked++
    }
}
await inspect('public/build')
await inspect('bootstrap/ssr')
assert.ok(checked >= 5, 'Both production client and SSR artifacts must be inspected')
console.log(`Production client/SSR fixture exclusion passed across ${checked} built files.`)
