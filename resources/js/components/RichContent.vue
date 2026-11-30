<script setup lang="ts">
import type { RichValue } from '../types/generated'
import '../../css/rich-content.css'

defineProps<{ value: RichValue | null }>()
</script>

<template>
    <!-- Audited raw-HTML boundary: only the server's renderer-produced RichValue,
         never canonical storage/editor HTML. TypeScript is not a sanitizer.
         No browser DOM transformation or provider activation is performed. -->
    <!-- eslint-disable-next-line vue/no-v-html -->
    <div class="rc-content" v-html="value?.html ?? ''" />
</template>
