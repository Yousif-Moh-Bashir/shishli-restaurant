<script setup>
import { reactive, ref } from 'vue'
import FieldErrors from '../components/FieldErrors.vue'
import { today } from '../utils'
import logo from '../../assets/images/logo/shishli-logo.webp'

const key = new URLSearchParams(location.hash.slice(1)).get('key')
const form = reactive({ sales_from: today() })
const busy = ref(false), error = ref(''), received = ref(false), errors = ref({})
const file = ref(null), picker = ref(null)
let creationKey
function selectFile(event) {
  file.value = event.target.files[0] ?? null
  creationKey = crypto.randomUUID()
  received.value = false
}
async function submit() {
  if (busy.value || !file.value) return
  busy.value = true
  error.value = ''
  errors.value = {}
  try {
    const data = new FormData()
    for (const [field, value] of Object.entries({ ...form, file: file.value, creation_key: creationKey })) data.set(field, value)
    const response = await fetch('/api/v1/finance/item-profits/cashier-upload', {
      method: 'POST', credentials: 'omit', headers: { Accept: 'application/json', 'X-Cashier-Upload-Key': key }, body: data,
    })
    const result = await response.json().catch(() => ({}))
    if (!response.ok || result.data?.status !== 'received') {
      errors.value = result.errors ?? {}
      error.value = ({
        403: 'رابط الرفع غير صالح أو ألغته الإدارة.',
        409: 'سبق رفع تقرير مطابق لهذا الفرع.',
        413: 'حجم الملف يتجاوز الحد المسموح.',
        429: 'محاولات كثيرة. انتظر دقيقة ثم حاول مجددًا.',
      })[response.status] || result.message || 'تعذر رفع التقرير.'
      return
    }
    received.value = true
    file.value = null
    picker.value.value = ''
  } catch {
    error.value = 'تعذر الاتصال بخدمة الرفع. حاول مرة أخرى.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <main class="cashier-upload" dir="rtl">
  <img :src="logo" alt="شيشلي فرش" class="cashier-logo">
  <h1>رفع تقرير المبيعات</h1>
  <p v-if="!key" class="notice" role="status">افتح رابط الرفع الخاص الذي أرسلته الإدارة.</p>
  <form v-else class="card report-panel" @submit.prevent="submit">
    <div class="form-grid">
      <label>تاريخ المبيعات<input v-model="form.sales_from" type="date" :max="today()" :disabled="busy" required></label>
    </div>
    <input ref="picker" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" class="cashier-file-picker" hidden @change="selectFile">
    <div class="actions">
      <button type="button" :disabled="busy" @click="picker.click()">اختيار ملف XLSX</button>
      <span v-if="file" dir="auto">{{ file.name }}</span>
      <button class="primary" type="submit" :disabled="busy || !file">{{ busy ? 'جارٍ الرفع…' : 'رفع التقرير' }}</button>
    </div>
    <p v-if="received" class="notice success" role="status">تم استلام التقرير وحفظه للمراجعة.</p>
    <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
    <FieldErrors :errors="errors" />
  </form>
  </main>
</template>

<style scoped>
.cashier-upload { max-width: 42rem; padding: clamp(1rem, 4vw, 2rem); }
.cashier-logo { width: 7rem; height: auto; }
.cashier-upload h1 { margin-block: .5rem 1rem; font-size: 1.5rem; }
.report-panel { display: grid; gap: .8rem; padding: clamp(.9rem, 2vw, 1.25rem); }
.cashier-file-picker { display: none; }
</style>
