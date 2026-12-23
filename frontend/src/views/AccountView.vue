<script setup lang="ts">
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
</script>

<template>
  <section v-if="auth.user">
    <h1 class="page-title">My account</h1>
    <dl class="card mt-6 grid max-w-md grid-cols-[auto_1fr] gap-x-6 gap-y-2 p-4">
      <dt class="text-ink-soft">Name</dt>
      <dd class="wrap-anywhere" data-test="account-name">{{ auth.user.name }}</dd>
      <dt class="text-ink-soft">Email</dt>
      <dd class="wrap-anywhere">{{ auth.user.email }}</dd>
      <dt class="text-ink-soft">Role</dt>
      <dd data-test="account-role">{{ auth.user.role }}</dd>
    </dl>
  </section>
</template>
