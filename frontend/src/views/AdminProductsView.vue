<script setup lang="ts">
import { nextTick, onMounted, reactive, ref } from 'vue'
import FormField from '@/components/FormField.vue'
import { ApiError, uploadToStorage } from '@/api/http'
import {
  adjustStock,
  createProduct,
  createUploadForm,
  deleteProduct,
  getProduct,
  listProducts,
  updateProduct,
} from '@/api/products'
import { formatPrice, parsePrice, priceInput } from '@/lib/money'
import type { FieldErrors, Paginated, Product } from '@/types/api'

/** Mirrors App\Support\ProductImages (TYPES, MAX_BYTES); the server and storage check again. */
const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp']
const MAX_IMAGE_BYTES = 2 * 1024 * 1024

// --- the list --------------------------------------------------------------------------------
const listState = ref<'loading' | 'ready' | 'error'>('loading')
const list = ref<Paginated<Product> | null>(null)
const listError = ref('')
const page = ref(1)
let latestList = 0

async function loadList() {
  const ticket = ++latestList
  listState.value = 'loading'
  try {
    const result = await listProducts({ page: page.value })
    if (ticket !== latestList) return
    if (result.meta.page > result.meta.last_page) {
      // The last product of the last page was deleted: show the page that is last now.
      page.value = result.meta.last_page
      await loadList()
      return
    }
    list.value = result
    listState.value = 'ready'
  } catch (err) {
    if (ticket !== latestList) return
    listError.value = err instanceof ApiError ? err.message : 'Could not load the products.'
    listState.value = 'error'
  }
}

function goToPage(next: number) {
  page.value = next
  void loadList()
}

onMounted(loadList)

// --- the create / edit form ------------------------------------------------------------------
const editing = ref<Product | null>(null)
const form = reactive({ name: '', description: '', price: '', stock: '0' })
const file = ref<File | null>(null)
const removeImage = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)
const formElement = ref<HTMLFormElement | null>(null)
const nameField = ref<InstanceType<typeof FormField> | null>(null)
const step = ref<'idle' | 'uploading' | 'saving'>('idle')
const fieldErrors = ref<FieldErrors>({})
const formError = ref('')
const notice = ref('')

function resetForm() {
  editing.value = null
  Object.assign(form, { name: '', description: '', price: '', stock: '0' })
  file.value = null
  removeImage.value = false
  if (fileInput.value) fileInput.value.value = ''
  fieldErrors.value = {}
  formError.value = ''
}

/** Fills the form and moves there: it is above the list, on a phone far out of sight. */
async function edit(product: Product) {
  resetForm()
  editing.value = product
  Object.assign(form, {
    name: product.name,
    description: product.description ?? '',
    price: priceInput(product.price_cents),
    stock: String(product.stock),
  })
  notice.value = ''
  await nextTick()
  formElement.value?.scrollIntoView({ block: 'start' })
  nameField.value?.focus()
}

/** The Cancel button disappears with this, so the focus goes back to the row's Edit button. */
function cancelEdit() {
  const id = editing.value?.id
  resetForm()
  document.getElementById(`edit-${id}`)?.focus()
}

function pickFile(event: Event) {
  const picked = (event.target as HTMLInputElement).files?.[0] ?? null
  fieldErrors.value = { ...fieldErrors.value, image_key: [] }
  if (picked && !IMAGE_TYPES.includes(picked.type)) {
    fieldErrors.value.image_key = ['Choose a JPEG, PNG or WebP image.']
    file.value = null
  } else if (picked && picked.size > MAX_IMAGE_BYTES) {
    fieldErrors.value.image_key = ['The image must be at most 2 MB.']
    file.value = null
  } else {
    file.value = picked
  }
}

/** Checks what the browser can check, so obvious mistakes need no round trip. */
function localErrors(): FieldErrors {
  const errors: FieldErrors = {}
  if (parsePrice(form.price) === null) {
    errors.price_cents = [
      'Enter a price like 12.50 or 12,50. A number like 4,500 is unclear: write 4500 or 4.50.',
    ]
  }
  if (!editing.value && !/^\d+$/.test(form.stock.trim())) {
    errors.stock = ['Enter the starting stock as a whole number (0 or more).']
  }
  return errors
}

async function save() {
  formError.value = ''
  notice.value = ''
  fieldErrors.value = localErrors()
  if (Object.keys(fieldErrors.value).length > 0) return

  try {
    // 1. The image goes straight from the browser to storage, never through the API.
    let imageKey: string | null | undefined
    if (file.value) {
      step.value = 'uploading'
      const uploadForm = await createUploadForm(file.value)
      await uploadToStorage(uploadForm, file.value)
      imageKey = uploadForm.key
    } else if (removeImage.value) {
      imageKey = null
    }

    // 2. The product, with the key of the uploaded image.
    step.value = 'saving'
    const fields = {
      name: form.name.trim(),
      description: form.description.trim() || null,
      price_cents: parsePrice(form.price) as number,
      ...(imageKey !== undefined ? { image_key: imageKey } : {}),
    }
    const saved = editing.value
      ? await updateProduct(editing.value.id, fields)
      : await createProduct({ ...fields, stock: Number(form.stock.trim()) })

    notice.value = editing.value ? `Saved “${saved.name}”.` : `Created “${saved.name}”.`
    resetForm()
    await loadList()
  } catch (err) {
    if (err instanceof ApiError && err.code === 'VALIDATION_FAILED') {
      fieldErrors.value = err.fields
    } else {
      formError.value = err instanceof ApiError ? err.message : 'Could not save the product. Try again.'
      if (!(err instanceof ApiError)) console.error(err)
    }
  } finally {
    step.value = 'idle'
  }
}

// --- stock and delete, per row ---------------------------------------------------------------
const stockDelta = reactive<Record<number, string>>({})
const rowError = reactive<Record<number, string>>({})
const rowBusy = reactive<Record<number, boolean>>({})

async function applyStock(product: Product) {
  rowError[product.id] = ''
  const text = (stockDelta[product.id] ?? '').trim()
  if (!/^[+-]?\d+$/.test(text) || Number(text) === 0) {
    rowError[product.id] = 'Enter a whole number to add, or a negative one to remove (e.g. 5 or -2).'
    return
  }
  rowBusy[product.id] = true
  try {
    const updated = await adjustStock(product.id, Number(text))
    product.stock = updated.stock
    stockDelta[product.id] = ''
  } catch (err) {
    if (err instanceof ApiError && err.status >= 400 && err.status < 500) {
      // A definite refusal (409 below 0, 422, 404): nothing changed.
      rowError[product.id] = err.message
    } else {
      // No answer, or a 5xx: the change may have been applied. Sending the same delta again
      // could apply it twice, so clear it and show the real stock instead.
      stockDelta[product.id] = ''
      rowError[product.id] =
        'No clear answer: this change may or may not have been applied, and may still be in progress. The stock shown below has been reloaded; reload the page in a moment and check it before changing it again.'
      await reloadStock(product)
    }
  } finally {
    rowBusy[product.id] = false
  }
}

async function reloadStock(product: Product) {
  try {
    product.stock = (await getProduct(product.id)).stock
  } catch {
    rowError[product.id] =
      'No clear answer: this change may or may not have been applied, and the current stock could not be loaded. Reload the page and check the stock before changing it again.'
  }
}

async function remove(product: Product) {
  if (!window.confirm(`Delete “${product.name}”? It disappears from the shop.`)) return
  rowBusy[product.id] = true
  rowError[product.id] = ''
  try {
    await deleteProduct(product.id)
    if (editing.value?.id === product.id) resetForm()
    await loadList()
  } catch (err) {
    rowError[product.id] = err instanceof ApiError ? err.message : 'Could not delete the product.'
  } finally {
    rowBusy[product.id] = false
  }
}
</script>

<template>
  <section>
    <h1 class="page-title">Manage products</h1>

    <form
      ref="formElement"
      class="card mt-6 space-y-4 p-4"
      data-test="product-form"
      @submit.prevent="save"
    >
      <h2 class="text-lg font-semibold wrap-anywhere">{{ editing ? `Edit “${editing.name}”` : 'New product' }}</h2>
      <FormField id="name" ref="nameField" v-model="form.name" label="Name" :errors="fieldErrors.name" />
      <div>
        <label for="description" class="field-label">Description (optional)</label>
        <textarea
          id="description"
          v-model="form.description"
          rows="3"
          class="field mt-1 block w-full"
        />
        <p v-if="fieldErrors.description?.length" class="mt-1 text-sm text-danger">
          {{ fieldErrors.description.join(' ') }}
        </p>
      </div>
      <div class="grid gap-4 sm:grid-cols-2">
        <FormField id="price" v-model="form.price" label="Price (USD)" :errors="fieldErrors.price_cents" />
        <FormField
          v-if="!editing"
          id="stock"
          v-model="form.stock"
          label="Starting stock"
          :errors="fieldErrors.stock"
        />
      </div>
      <div>
        <label for="image" class="field-label">Image (JPEG, PNG or WebP, up to 2 MB)</label>
        <input
          id="image"
          ref="fileInput"
          type="file"
          accept="image/jpeg,image/png,image/webp"
          class="mt-1 block w-full text-sm file:mr-3 file:rounded-control file:border file:border-solid file:border-field file:bg-surface file:px-3 file:py-1 file:font-medium"
          data-test="image"
          @change="pickFile"
        />
        <label v-if="editing?.image_url && !file" class="mt-2 flex items-center gap-2 text-sm">
          <input v-model="removeImage" type="checkbox" /> Remove the current image
        </label>
        <p v-if="fieldErrors.image_key?.length" class="mt-1 text-sm text-danger" data-test="image-error">
          {{ fieldErrors.image_key.join(' ') }}
        </p>
      </div>

      <p v-if="formError" role="alert" class="text-sm text-danger" data-test="form-error">{{ formError }}</p>
      <p v-if="notice" role="status" class="text-sm text-success wrap-anywhere" data-test="notice">{{ notice }}</p>

      <div class="flex gap-3">
        <button
          type="submit"
          :disabled="step !== 'idle'"
          class="btn btn-primary"
          data-test="save"
        >
          {{ step === 'uploading' ? 'Uploading image…' : step === 'saving' ? 'Saving…' : editing ? 'Save changes' : 'Create product' }}
        </button>
        <button
          v-if="editing"
          type="button"
          class="btn btn-secondary"
          :disabled="step !== 'idle'"
          data-test="cancel-edit"
          @click="cancelEdit"
        >
          Cancel
        </button>
      </div>
    </form>

    <div v-if="listState === 'loading'" class="mt-6 animate-pulse space-y-2" aria-busy="true" data-test="skeleton">
      <div v-for="n in 4" :key="n" class="h-12 rounded-control bg-line" />
    </div>
    <div v-else-if="listState === 'error'" role="alert" class="mt-6 notice notice-danger">
      <p>{{ listError }}</p>
      <button type="button" class="btn btn-primary btn-sm mt-3" @click="loadList">Try again</button>
    </div>
    <p v-else-if="list && list.meta.total === 0" class="mt-6 text-ink-soft" data-test="empty">
      No products yet. Create the first one above.
    </p>
    <template v-else-if="list">
      <ul class="card mt-6 divide-y divide-line" data-test="rows">
        <li v-for="product in list.data" :key="product.id" class="flex flex-wrap items-center gap-3 px-4 py-3">
          <img v-if="product.image_url" :src="product.image_url" alt="" class="h-12 w-12 rounded-control object-cover" />
          <div v-else class="h-12 w-12 rounded-control bg-muted" />
          <div class="min-w-40 flex-1">
            <p class="font-medium wrap-anywhere">{{ product.name }}</p>
            <p class="text-sm text-ink-soft">
              {{ formatPrice(product.price_cents) }} · <span data-test="row-stock">{{ product.stock }}</span> in stock
            </p>
          </div>
          <form class="flex items-center gap-2" @submit.prevent="applyStock(product)">
            <label :for="`delta-${product.id}`" class="sr-only">Change stock of {{ product.name }} by</label>
            <input
              :id="`delta-${product.id}`"
              v-model="stockDelta[product.id]"
              inputmode="numeric"
              placeholder="+5 / -2"
              class="field w-24 py-1 text-sm"
              :data-test="`delta-${product.id}`"
            />
            <button type="submit" class="btn btn-secondary btn-sm" :disabled="rowBusy[product.id]">
              Apply
            </button>
          </form>
          <button
            :id="`edit-${product.id}`"
            type="button"
            class="link text-sm"
            :aria-label="`Edit ${product.name}`"
            :data-test="`edit-${product.id}`"
            @click="edit(product)"
          >
            Edit
          </button>
          <button
            type="button"
            class="text-sm text-danger underline underline-offset-2 disabled:opacity-50"
            :aria-label="`Delete ${product.name}`"
            :disabled="rowBusy[product.id]"
            :data-test="`delete-${product.id}`"
            @click="remove(product)"
          >
            Delete
          </button>
          <p v-if="rowError[product.id]" role="alert" class="w-full text-sm text-danger" :data-test="`row-error-${product.id}`">
            {{ rowError[product.id] }}
          </p>
        </li>
      </ul>
      <nav v-if="list.meta.last_page > 1" class="mt-4 flex items-center justify-between" aria-label="Pages">
        <button type="button" class="btn btn-secondary btn-sm" :disabled="page <= 1" @click="goToPage(page - 1)">
          Previous
        </button>
        <span class="text-sm text-ink-soft">Page {{ list.meta.page }} of {{ list.meta.last_page }}</span>
        <button
          type="button"
          class="btn btn-secondary btn-sm"
          :disabled="page >= list.meta.last_page"
          data-test="next"
          @click="goToPage(page + 1)"
        >
          Next
        </button>
      </nav>
    </template>
  </section>
</template>
