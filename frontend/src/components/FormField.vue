<script setup lang="ts">
/** A labelled input with the server's error messages for that field underneath. */
const model = defineModel<string>({ required: true })

defineProps<{
  id: string
  label: string
  type?: string
  autocomplete?: string
  errors?: string[]
}>()
</script>

<template>
  <div>
    <label :for="id" class="block text-sm font-medium text-gray-700">{{ label }}</label>
    <input
      :id="id"
      v-model="model"
      :type="type ?? 'text'"
      :autocomplete="autocomplete"
      :aria-invalid="errors?.length ? 'true' : undefined"
      :aria-describedby="errors?.length ? `${id}-error` : undefined"
      required
      class="mt-1 block w-full rounded border border-gray-300 px-3 py-2 focus:border-gray-900 focus:ring-1 focus:ring-gray-900 focus:outline-none aria-invalid:border-red-600"
    />
    <p v-if="errors?.length" :id="`${id}-error`" :data-test="`${id}-error`" class="mt-1 text-sm text-red-700">
      {{ errors.join(' ') }}
    </p>
  </div>
</template>
