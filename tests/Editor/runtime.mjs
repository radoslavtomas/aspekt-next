import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { spawnSync } from 'node:child_process'
import { chromium } from '@playwright/test'

// Focused schema probe, not the independent full Livewire -> Inertia journey.
// No listener, .env, real storage, source record or remote provider is used.
const fixture = '<div data-rc-grid="2"><div data-rc-span="1">Grid text</div><div data-rc-span="1"><p>Second</p></div></div>'
    + '<table><caption>Title</caption><thead><tr><th scope="col">Head</th></tr></thead><tbody><tr><td colspan="2">Cell</td></tr></tbody></table>'
    + '<details open><summary>Disclosure</summary><div data-type="detailsContent"><p>Details</p></div></details>'
    + '<ul data-type="taskList"><li data-type="taskItem" data-checked="true"><p>Done</p></li></ul>'
    + '<p class="rc-align-center"><span class="rc-color-a220e8">Color</span><img alt="Synthetic" data-rc-media="fixtures/image.png" data-rc-identity="files:7"><a data-rc-media="fixtures/file.pdf" data-rc-identity="downloads:8">Attachment</a></p>'
    + '<div data-rc-embed="youtube" data-rc-id="abcdefghijk"><a href="https://www.youtube.com/watch?v=abcdefghijk">Video on YouTube</a></div>'

function php(operation, input) {
    const code = `require 'tests/bootstrap.php'; $b=new App\\Filament\\RichContent\\EditorContent('pages','body_sk',new App\\Support\\RichContent\\ContentPolicy); $input=stream_get_contents(STDIN); print json_encode($b->${operation}(${operation === 'hydrate' ? '$input' : 'json_decode($input,true,64,JSON_THROW_ON_ERROR)'}),JSON_THROW_ON_ERROR);`
    const result = spawnSync('php', ['-r', code], { input, encoding: 'utf8' })
    assert.equal(result.status, 0, result.stderr)
    return JSON.parse(result.stdout)
}

const runtime = 'data:text/javascript;base64,' + (await readFile('vendor/filament/forms/dist/components/rich-editor.js')).toString('base64')
const custom = 'data:text/javascript;base64,' + (await readFile('public/js/filament/rich-content/canonical.js')).toString('base64')
const browser = await chromium.launch({ headless: true })
try {
    const page = await browser.newPage()
    const requests = []
    await page.route('**/*', (route) => { requests.push(route.request().url()); return route.abort() })
    const state = php('hydrate', fixture)
    const result = await page.evaluate(async ({ runtime, custom, state }) => {
        await import(runtime)
        const { default: factory } = await import(custom)
        const { Node, Mark, Editor } = window.FilamentRichEditor.tiptap.core
        // The bundled core is real. Minimal standard nodes avoid copying the
        // Filament component's Alpine/Livewire integration into this probe.
        const simple = (name, tag, content = 'inline*', extra = {}) => Node.create({
            name, group: 'block', content,
            parseHTML: () => [{ tag }],
            renderHTML: () => [tag, 0],
            ...extra,
        })
        const extensions = [
            Node.create({ name: 'doc', topNode: true, content: 'block+' }),
            Node.create({ name: 'text', group: 'inline' }),
            simple('paragraph', 'p'), simple('heading', 'h2'),
            simple('blockquote', 'blockquote', 'block+'), simple('codeBlock', 'pre', 'text*'),
            simple('bulletList', 'ul', 'listItem+'), simple('orderedList', 'ol', 'listItem+'),
            simple('listItem', 'li', 'paragraph block*'),
            simple('hardBreak', 'br', undefined, { inline: true, group: 'inline', atom: true, renderHTML: () => ['br'] }),
            simple('horizontalRule', 'hr', undefined, { atom: true, renderHTML: () => ['hr'] }),
            simple('detailsSummary', 'summary'), simple('detailsContent', 'div', 'block+'),
            ...['bold', 'italic', 'underline', 'strike', 'code', 'subscript', 'superscript', 'highlight'].map((name) =>
                Mark.create({ name, renderHTML: () => ['span', 0] })),
            ...['bridge', 'image', 'customBlock', 'link', 'details', 'tableKit'].map(factory),
        ]
        const element = document.createElement('div')
        document.body.append(element)
        const editor = new Editor({ element, extensions, content: state })
        editor.schema.nodeFromJSON(state).check()
        const reopened = editor.getJSON()
        const data = new DataTransfer()
        data.setData('text/plain', 'Plain synthetic paste')
        data.setData('text/html', '<img src="https://provider.invalid/image" onerror="window.executed=true"><iframe src="https://provider.invalid/frame"></iframe>')
        element.querySelector('[contenteditable]').dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }))
        const pasted = editor.getText()
        editor.commands.setContent({ type: 'doc', content: [
            { type: 'paragraph', content: [{ type: 'image', attrs: { src: 'https://provider.invalid/image', onerror: 'window.executed=true' } }] },
            { type: 'customBlock', attrs: { preview: btoa('<img src="https://provider.invalid/preview">') } },
        ] })
        return {
            reopened, pasted,
            // ProseMirror's own empty-src-free caret separator is inert.
            forbidden: element.querySelectorAll('img:not(.ProseMirror-separator),iframe,svg,script,[src],[onerror],[onclick]').length,
            markup: element.innerHTML,
            executed: Boolean(window.executed),
        }
    }, { runtime, custom, state })
    assert.match(result.pasted, /Plain synthetic paste/)
    assert.equal(result.forbidden, 0, result.markup)
    assert.equal(result.executed, false)
    const canonical = php('persist', JSON.stringify(result.reopened))
    for (const expected of ['data-rc-grid="2"', '<caption>Title</caption>', 'scope="col"', 'data-checked="true"', 'rc-color-a220e8', 'data-rc-media="fixtures/image.png"', 'data-rc-identity="downloads:8"', 'data-rc-embed="youtube"']) {
        assert.ok(canonical.includes(expected), expected)
    }
    assert.equal(requests.length, 0, 'No provider or media request may be attempted')
    console.log(`Chromium ${browser.version()}: PHP canonical -> browser schema -> PHP persistence, hostile plain-only paste and forged load-capable nodes passed; zero requests.`)
} finally {
    await browser.close()
}
