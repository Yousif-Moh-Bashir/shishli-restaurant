<script setup>
import { computed, ref, watch } from 'vue'
import { itemProfitsApi } from '../itemProfitsApi'

const props = defineProps({ branch: String, filter: Boolean, disabled: Boolean, original: String })
const value = defineModel({ type: String, default: '' })
const options = ref({ restaurant: [], legacy: [] })
const failed = ref(false), loading = ref(false), retry = ref(0)
const legacy = computed(() => props.filter ? options.value.legacy
  : props.original && !options.value.restaurant.includes(props.original) ? [props.original] : [])
const keyFor = name => props.filter ? 'c' + name : name

watch([() => props.branch, retry], async ([branch], _, onCleanup) => {
  options.value = { restaurant: [], legacy: [] }
  failed.value = false
  if (!branch) return
  const request = new AbortController()
  onCleanup(() => request.abort())
  loading.value = true
  try {
    const result = await itemProfitsApi.categories(branch, request.signal)
    if (!request.signal.aborted) options.value = result
  } catch {
    if (!request.signal.aborted) failed.value = true
  } finally {
    if (!request.signal.aborted) loading.value = false
  }
}, { immediate: true })
</script>

<template>
  <select v-model="value" :disabled="disabled || !branch || loading" aria-label="التصنيف">
    <option v-if="filter" value="">جميع التصنيفات</option>
    <option :value="filter ? 'unclassified' : ''">بدون تصنيف</option>
    <option v-for="name in options.restaurant" :key="name" :value="keyFor(name)">{{ name }}</option>
    <optgroup v-if="legacy.length" label="تصنيفات محفوظة سابقًا">
      <option v-for="name in legacy" :key="name" :value="keyFor(name)">{{ name }}</option>
    </optgroup>
  </select>
  <small v-if="loading" role="status">جارٍ تحميل التصنيفات…</small>
  <button v-if="failed" type="button" :disabled="disabled" @click="retry++">إعادة تحميل التصنيفات</button>
</template>
