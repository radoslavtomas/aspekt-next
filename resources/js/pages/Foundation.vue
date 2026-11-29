<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import type { SharedProps } from '../types/generated'

defineProps<SharedProps>()
</script>

<template>
    <Head :title="shell.title" />
    <a class="skip-link" href="#main">{{ shell.skip }}</a>
    <div class="site-shell">
        <header>
            <p class="brand">{{ shell.title }}</p>
            <nav :aria-label="shell.language">
                <a href="/language/sk" lang="sk" :aria-current="locale === 'sk' ? 'true' : undefined">Slovensky</a>
                <a href="/language/en" lang="en" :aria-current="locale === 'en' ? 'true' : undefined">English</a>
            </nav>
        </header>
        <main id="main" tabindex="-1">
            <h1>{{ shell.status }}</h1>
            <p>{{ shell.description }}</p>
        </main>
    </div>
</template>
