/**
 * Admin-only canonical schema mirror. PHP's EditorDocument -> core transformer
 * is the trust boundary. This never converts stored HTML into render HTML.
 * Query-selected overrides replace load-capable native nodes; no bundler or
 * second ProseMirror instance is needed. Never import into the public bundle.
 */
export default function canonicalExtension() {
    const { Node, Mark, Extension } = window.FilamentRichEditor.tiptap.core
    const { Plugin } = window.FilamentRichEditor.tiptap.pmState
    const selected = new URL(import.meta.url).searchParams.get('extension')
    const names = [
        'class', 'id', 'href', 'target', 'rel', 'alt', 'scope', 'colspan', 'rowspan',
        'span', 'start', 'open', 'data-type', 'data-checked', 'data-rc-grid',
        'data-rc-span', 'data-rc-layout', 'data-rc-stack', 'data-rc-embed', 'data-rc-id',
        'data-rc-media', 'data-rc-identity', 'data-rc-unavailable',
    ]
    const attributes = () => Object.fromEntries(names.map((name) => [name, {
        default: null,
        parseHTML: (element) => element.getAttribute(name),
        renderHTML: (attrs) => attrs[name] === null || attrs[name] === undefined ? {} : { [name]: attrs[name] },
    }]))
    const node = (name, tag, selector, content, extra = {}) => Node.create({
        name, group: 'block', content, priority: 200,
        addAttributes: attributes,
        parseHTML: () => [{ tag: selector }],
        renderHTML: ({ HTMLAttributes }) => [tag, HTMLAttributes, 0],
        ...extra,
    })
    if (selected === 'image') {
        // Retire the built-in src-loading image. Client-injected image JSON
        // cannot become a request, even before the next server round trip.
        return Node.create({
            name: 'image', inline: true, group: 'inline', atom: true,
            parseHTML: () => [],
            renderHTML: () => ['span', {}, 'Image unavailable'],
        })
    }
    if (selected === 'customBlock') {
        return Node.create({
            name: 'customBlock', group: 'block', atom: true,
            parseHTML: () => [],
            renderHTML: () => ['div', {}, 'Unsupported block'],
        })
    }
    if (selected === 'link') {
        return Mark.create({
            name: 'link', inclusive: false, priority: 200,
            addAttributes: attributes,
            parseHTML: () => [{ tag: 'a' }],
            // No navigation is possible in the editor. Metadata survives save.
            renderHTML: ({ HTMLAttributes }) => {
                const { href: _href, target: _target, ...inert } = HTMLAttributes
                return ['a', inert, 0]
            },
            addCommands() {
                return {
                    setLink: (attrs) => ({ commands }) => commands.setMark('link', attrs),
                    toggleLink: (attrs) => ({ commands }) => commands.toggleMark('link', attrs),
                    unsetLink: () => ({ commands }) => commands.unsetMark('link'),
                }
            },
        })
    }
    if (selected === 'details') {
        return node('details', 'details', 'details', 'detailsSummary detailsContent', {
            defining: true, isolating: true,
        })
    }
    if (selected === 'tableKit') {
        // Retain caption and section semantics instead of flattening through
        // native TableKit's tableRow+ grammar. No upload/resize UI is installed.
        return Extension.create({
            name: 'tableKit',
            addExtensions: () => [
                node('table', 'table', 'table', 'rcCaption? rcColgroup* (rcThead|rcTbody|rcTfoot|tableRow)+', { isolating: true }),
                node('tableRow', 'tr', 'tr', '(tableCell|tableHeader)+'),
                node('tableCell', 'td', 'td', 'block+', { isolating: true }),
                node('tableHeader', 'th', 'th', 'block+', { isolating: true }),
            ],
        })
    }
    return Extension.create({
        name: 'rcCanonical',
        addGlobalAttributes: () => [{
            types: ['paragraph', 'heading', 'blockquote', 'codeBlock', 'bulletList', 'orderedList', 'listItem', 'detailsSummary', 'detailsContent', 'horizontalRule'],
            attributes: attributes(),
        }],
        addExtensions: () => [
            node('rcGrid', 'div', 'div[data-rc-grid]', 'rcColumn+'),
            node('rcColumn', 'div', 'div[data-rc-span]', 'block+'),
            node('rcDiv', 'div', 'div:not([data-rc-grid]):not([data-rc-span]):not([data-rc-embed]):not([data-type])', 'block+'),
            node('taskList', 'ul', 'ul[data-type="taskList"]', 'taskItem+'),
            node('taskItem', 'li', 'li[data-type="taskItem"]', 'paragraph block*', {
                addAttributes: () => ({ ...attributes(), 'data-type': { default: 'taskItem' }, 'data-checked': { default: 'false' } }),
            }),
            node('rcCaption', 'caption', 'caption', 'inline*'),
            node('rcThead', 'thead', 'thead', 'tableRow+'),
            node('rcTbody', 'tbody', 'tbody', 'tableRow+'),
            node('rcTfoot', 'tfoot', 'tfoot', 'tableRow+'),
            node('rcColgroup', 'colgroup', 'colgroup', 'rcCol*'),
            node('rcCol', 'col', 'col', undefined, { atom: true, renderHTML: ({ HTMLAttributes }) => ['col', HTMLAttributes] }),
            node('rcEmbed', 'div', 'div[data-rc-embed]', undefined, {
                atom: true,
                renderHTML: ({ HTMLAttributes }) => ['div', HTMLAttributes, 'Video (external provider disabled)'],
            }),
            node('rcImage', 'img', 'img[data-rc-media]', undefined, {
                inline: true, group: 'inline', atom: true,
                // Never emit img/src or turn metadata into a storage URL.
                renderHTML: ({ HTMLAttributes }) => ['span', HTMLAttributes, HTMLAttributes.alt || 'Image (preview disabled)'],
                addNodeView: () => ({ node: image }) => {
                    const dom = document.createElement('span')
                    dom.textContent = image.attrs.alt || 'Image (preview disabled)'
                    dom.setAttribute('contenteditable', 'false')
                    return { dom }
                },
            }),
            node('rcUnavailable', 'span', 'span[data-rc-unavailable]', 'inline*', { inline: true, group: 'inline' }),
            Mark.create({
                name: 'rcFormat', priority: 200,
                addAttributes: attributes,
                parseHTML: () => [{ tag: 'span[class]:not([data-rc-media]):not([data-rc-unavailable])' }],
                renderHTML: ({ HTMLAttributes }) => ['span', HTMLAttributes, 0],
            }),
        ],
        addProseMirrorPlugins: () => [new Plugin({
            props: {
                handleDOMEvents: {
                    paste(view, event) {
                        // Intercept before ProseMirror parses clipboard HTML.
                        event.preventDefault()
                        const text = event.clipboardData?.getData('text/plain') ?? ''
                        if (text.length <= 262144) view.dispatch(view.state.tr.insertText(text))
                        return true
                    },
                    drop(_view, event) {
                        event.preventDefault()
                        return true
                    },
                },
            },
        })],
    })
}
