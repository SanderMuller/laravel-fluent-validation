<script setup lang="ts">
import { useData } from 'vitepress'

const { frontmatter } = useData()
</script>

<template>
    <p v-if="frontmatter.authorCredit !== false" class="author-credit">
        Built by <a href="https://github.com/SanderMuller">Sander Muller</a>,
        freelance Laravel developer at <a href="https://www.scode.nl">Scode</a>.
    </p>
</template>
