<script setup lang="ts">
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
</script>

<template>
  <section v-if="auth.user">
    <h1 class="text-2xl font-bold">My account</h1>
    <dl class="mt-6 grid grid-cols-[auto_1fr] gap-x-6 gap-y-2">
      <dt class="text-gray-600">Name</dt>
      <dd data-test="account-name">{{ auth.user.name }}</dd>
      <dt class="text-gray-600">Email</dt>
      <dd>{{ auth.user.email }}</dd>
      <dt class="text-gray-600">Role</dt>
      <dd data-test="account-role">{{ auth.user.role }}</dd>
    </dl>
  </section>
</template>
