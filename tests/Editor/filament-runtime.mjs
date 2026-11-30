import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import { spawnSync } from 'node:child_process'
import { chromium } from '@playwright/test'

function php(operation, input) {
    const code = `require 'tests/bootstrap.php'; $b=new App\\Filament\\RichContent\\EditorContent('pages','body_sk',new App\\Support\\RichContent\\ContentPolicy); $input=stream_get_contents(STDIN); print json_encode($b->${operation}(${operation === 'hydrate' ? '$input' : 'json_decode($input,true,64,JSON_THROW_ON_ERROR)'}),JSON_THROW_ON_ERROR);`
    const result = spawnSync('php', ['-r', code], { input, encoding: 'utf8' })
    assert.equal(result.status, 0, result.stderr)
    return JSON.parse(result.stdout)
}

const runtime = 'data:text/javascript;base64,' + (await readFile('vendor/filament/forms/dist/components/rich-editor.js')).toString('base64')
const custom = await readFile('public/js/filament/rich-content/canonical.js', 'utf8')
const asset = 'http://127.0.0.1/__editor_schema_probe/canonical.js'
const browser = await chromium.launch({ headless: true })
try {
    const page = await browser.newPage()
    const unexpected = []
    const errors = []
    page.on('pageerror', (error) => errors.push(error.message))
    page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()) })
    // Intercept only this synthetic local asset in-memory. No listener or
    // outbound server exists; every other attempted request is a test failure.
    await page.route('**/*', (route) => {
        if (route.request().url().startsWith(asset + '?extension=')) {
            return route.fulfill({ contentType: 'text/javascript', headers: { 'Access-Control-Allow-Origin': '*' }, body: custom })
        }
        unexpected.push(route.request().url())
        return route.abort()
    })
    const codeText = '\n'.repeat(9) + 'Synthetic PRE\n  indented\n'
    // The HTML parser interprets ten raw PRE-leading LF as nine text LF.
    const initial = php('hydrate', '<h2 class="rc-align-center">Synthetic heading</h2><pre>\n' + codeText + '</pre>')
    assert.ok(!JSON.stringify(initial).includes('rcCodeText'))
    const result = await page.evaluate(async ({ runtime, asset, initial }) => {
        const { default: makeComponent } = await import(runtime)
        const wrapper = document.createElement('div')
        const target = document.createElement('div')
        wrapper.append(target)
        document.body.append(wrapper)
        window.Alpine = { debounce: (callback) => callback }
        const component = makeComponent({
            state: initial, statePath: 'data.body', key: 'body', livewireId: 'synthetic',
            extensions: ['bridge', 'image', 'customBlock', 'link', 'details', 'tableKit'].map((name) => asset + '?extension=' + name),
            floatingToolbars: {}, mergeTags: {}, mentions: [], textColors: {},
            canAttachFiles: false, hasResizableImages: false, isDisabled: false,
            linkProtocols: ['http', 'https', 'mailto', 'tel'], label: 'Synthetic heading',
        })
        Object.assign(component, {
            $el: wrapper, $refs: { editor: target }, $wire: { commit() {} },
            $watch() {}, $dispatch() {}, $nextTick: (callback) => callback(),
        })
        await component.init()
        const editor = component.getEditor()
        editor.commands.setTextSelection(2)
        editor.commands.insertContent(' edited')
        const state = editor.getJSON()
        editor.schema.nodeFromJSON(state).check()
        const headingAttributes = state.content[0].attrs
        component.destroy()
        return { state, headingAttributes }
    }, { runtime, asset, initial })
    assert.equal(Object.keys(result.headingAttributes).length, 25)
    assert.equal(result.headingAttributes.level, 2)
    assert.equal(result.headingAttributes.textAlign, 'start')
    assert.equal(result.state.content[1].content[0].text, codeText)
    let canonical = php('persist', JSON.stringify(result.state))
    assert.match(canonical, /^<h2 class="rc-align-center">.*edited.*<\/h2>/)
    for (let cycle = 0; cycle < 2; cycle++) {
        const reopened = php('hydrate', canonical)
        assert.equal(reopened.content[1].content[0].text, codeText)
        assert.ok(!JSON.stringify(reopened).includes('rcCodeText'))
        canonical = php('persist', JSON.stringify(reopened))
        assert.ok(canonical.includes('<pre><code>' + codeText + '</code></pre>'))
    }
    assert.equal(unexpected.length, 0, 'No unrelated requests')
    assert.deepEqual(errors, [])
    console.log(`Chromium ${browser.version()}: full installed Filament editor edited 25-attribute heading and HTML -> PHP editor -> browser -> save/reopen preserved exactly nine leading PRE LF; private parse metadata absent.`)
} finally {
    await browser.close()
}
