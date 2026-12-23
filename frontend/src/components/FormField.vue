<script setup lang="ts">
/** A labelled input with the server's error messages for that field underneath. */
import { ref } from 'vue'

const model = defineModel<string>({ required: true })

defineProps<{
  id: string
  label: string
  type?: string
  autocomplete?: string
  errors?: string[]
}>()

const input = ref<HTMLInputElement | null>(null)
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <div>
    <label :for="id" class="field-label">{{ label }}</label>
    <input
      :id="id"
      ref="input"
      v-model="model"
      :type="type ?? 'text'"
      :autocomplete="autocomplete"
      :aria-invalid="errors?.length ? 'true' : undefined"
      :aria-describedby="errors?.length ? `${id}-error` : undefined"
      required
      class="field mt-1 block w-full"
    />
    <p v-if="errors?.length" :id="`${id}-error`" :data-test="`${id}-error`" class="mt-1 text-sm text-danger">
      {{ errors.join(' ') }}
    </p>
  </div>
</template>
