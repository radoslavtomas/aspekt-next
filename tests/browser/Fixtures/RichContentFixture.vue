<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3'
import RichContent from '../../../resources/js/components/RichContent.vue'
import type { RichValue } from '../../../resources/js/types/generated'

const page = usePage<{ value: RichValue; locale: 'sk' | 'en'; revision: number }>()
</script>

<template>
    <Head title="Synthetic rich-content assurance" />
    <main id="assurance-main">
        <h1>{{ page.props.locale === 'sk' ? 'Syntetický obsah' : 'Synthetic content' }}</h1>
        <p id="assurance-revision">Saved revision {{ page.props.revision }}</p>
        <RichContent id="assurance-rich" :value="page.props.value" />
        <a href="/_assurance/rich-content/editor">Reopen real editor</a>
    </main>
</template>
