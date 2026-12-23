<script setup lang="ts">
import { RouterLink } from 'vue-router'
</script>

<template>
  <section class="mx-auto max-w-md py-12 text-center">
    <h1 class="page-title">Page not found</h1>
    <p class="mt-2 text-ink-soft">There is nothing at this address. It may have been mistyped or moved.</p>
    <RouterLink to="/" class="btn btn-primary mt-6">Browse products</RouterLink>
  </section>
</template>
