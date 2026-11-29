import js from '@eslint/js'
import vue from 'eslint-plugin-vue'
import ts from 'typescript-eslint'
import globals from 'globals'

export default ts.config(
    { ignores: ['vendor/**', 'node_modules/**', 'public/**', 'bootstrap/ssr/**', 'storage/**', 'playwright-report/**', 'test-results/**'] },
    js.configs.recommended,
    ...ts.configs.recommended,
    ...vue.configs['flat/recommended'],
    {
        files: ['**/*.vue'],
        languageOptions: { parserOptions: { parser: ts.parser } },
        rules: { 'vue/multi-word-component-names': 'off', 'vue/html-indent': ['error', 4], 'vue/max-attributes-per-line': 'off', 'vue/singleline-html-element-content-newline': 'off' },
    },
    { languageOptions: { globals: { ...globals.node, ...globals.browser } } },
)
