<script setup>
import { onUnmounted, ref } from 'vue'
import { itemProfitsApi } from '../itemProfitsApi'
import { errorMessage } from '../utils'
import { cashierColumns } from '../ocr/geometry'
import { matchItem } from '../ocr/matching'

const props = defineProps({ photos: Array, branch: String, apply: Function })
const running = ref(false), status = ref(''), progress = ref(0), error = ref('')
const rows = ref([]), layouts = ref({}), editing = ref(null), corners = ref([])
let operation

function mark(event) {
  const rect = event.currentTarget.getBoundingClientRect()
  corners.value.push([(event.clientX - rect.left) / rect.width, (event.clientY - rect.top) / rect.height])
  if (corners.value.length === 4) {
    const { uuid, column } = editing.value
    layouts.value[uuid] = { ...cashierColumns, ...layouts.value[uuid], [column]: [...corners.value] }
    editing.value = null
  }
}

async function start() {
  if (rows.value.length && !window.confirm('هل تريد استبدال اقتراحات القراءة الحالية؟ ستبقى أسطر المراجعة كما هي.')) return
  const controller = new AbortController()
  operation = controller
  const { signal } = controller
  running.value = true
  error.value = ''; progress.value = 0; status.value = 'جارٍ تجهيز محرك القراءة'
  try {
    const { readCashierPhoto } = await import('../ocr/engine')
    const catalog = []
    let page = 1
    let response
    do {
      signal.throwIfAborted()
      response = await itemProfitsApi.list({ branch_uuid: props.branch, status: 'active', page: page++ })
      catalog.push(...response.data)
    } while (page <= response.last_page)
    const photos = [...props.photos]
    const results = []
    for (const [index, photo] of photos.entries()) {
      const found = await readCashierPhoto(photo.url, {
        signal, columns: layouts.value[photo.uuid],
        progress(column, state, fraction) {
          if (signal.aborted) return
          status.value = `صورة ${index + 1} من ${photos.length} · ${column === 'name' ? 'أسماء الأصناف' : 'الكميات'}`
          if (state === 'recognizing text') progress.value = (index + ((column === 'name' ? 1 : 0) + fraction) / 2) / photos.length
        },
      })
      for (const row of found) {
        const { item, suggestions } = matchItem(row.name, catalog)
        results.push({ ...row, page: index + 1, item, suggestions, selected: false })
      }
    }
    signal.throwIfAborted()
    rows.value = results
    status.value = results.length ? 'راجع الأسماء والكميات واختر الأسطر التي تريد إضافتها' : 'تعذّرت قراءة أي سطر. اضبط حدود الأعمدة أو استخدم الإدخال اليدوي.'
  } catch (failure) {
    if (!signal.aborted) error.value = errorMessage(failure)
    status.value = signal.aborted ? 'أُلغيت القراءة' : 'تعذّرت القراءة'
  } finally {
    running.value = false
  }
}

function apply() {
  const selected = rows.value.filter(row => row.selected)
  if (props.apply(selected) !== false) rows.value = rows.value.filter(row => !row.selected)
}

onUnmounted(() => operation?.abort())
</script>

<template>
  <section class="ocr" aria-label="القراءة التلقائية">
    <p>تجربة قراءة الصور على جهازك. تحقق من الاسم والكمية في الصورة قبل إضافة السطر.</p>
    <button type="button" :disabled="running || !photos.length" @click="start">بدء القراءة أو إعادتها</button>
    <button v-if="running" type="button" @click="operation.abort()">إلغاء القراءة</button>
    <progress v-if="running" :value="progress" max="1" aria-label="تقدم القراءة" />
    <p aria-live="polite">{{ status }}</p>
    <p v-if="error" role="alert">{{ error }}</p>
    <details v-if="!running">
      <summary>ضبط حدود الأعمدة لكل صورة</summary>
      <p>اضغط الزوايا بالترتيب من أعلى اليسار، أعلى اليمين، أسفل اليمين، أسفل اليسار. ابدأ تحت عنوان العمود واستبعد الإجماليات.</p>
      <div v-for="(photo, index) in photos" :key="photo.uuid">
        <button v-for="column in ['quantity', 'name']" :key="column" type="button"
          @click="editing = { uuid: photo.uuid, column }; corners = []">
          صورة {{ index + 1 }} · {{ column === 'quantity' ? 'الكمية' : 'اسم الصنف' }}
        </button>
        <template v-if="editing?.uuid === photo.uuid">
          <p>الزوايا المحددة {{ corners.length }} من 4</p>
          <img :src="photo.url" alt="صورة لتحديد زوايا العمود" @click="mark">
        </template>
      </div>
    </details>
    <div v-if="rows.length" class="ocr-table">
      <table aria-label="نتائج القراءة">
        <thead><tr><th>إضافة</th><th>الصورة</th><th>اسم الصنف المقروء</th><th>الكمية</th><th>المطابقة</th></tr></thead>
        <tbody>
          <tr v-for="(row, index) in rows" :key="index">
            <td><input v-model="row.selected" type="checkbox" :aria-label="`إضافة السطر ${index + 1}`"></td>
            <td>{{ row.page }}</td>
            <td>{{ row.name || 'غير واضح' }}</td>
            <td>{{ row.quantity ?? 'غير واضحة' }} <small v-if="row.uncertain"> · تحقق من السطر</small></td>
            <td>
              <span v-if="row.item">{{ row.item.name }}</span>
              <select v-else-if="row.suggestions.length" aria-label="اقتراحات المطابقة"
                @change="row.item = row.suggestions.find(item => item.uuid === $event.target.value)">
                <option value="">اختر مطابقة مقترحة</option>
                <option v-for="item in row.suggestions" :key="item.uuid" :value="item.uuid">{{ item.name }}</option>
              </select>
              <span v-else>بلا مطابقة</span>
            </td>
          </tr>
        </tbody>
      </table>
      <button type="button" :disabled="running || !rows.some(row => row.selected)" @click="apply">إضافة المحدد إلى المراجعة</button>
    </div>
  </section>
</template>

<style scoped>
.ocr { margin-block: 1rem; }
.ocr button { margin: .25rem; }
.ocr-table { overflow-x: auto; }
.ocr img { display: block; max-width: min(100%, 36rem); cursor: crosshair; }
progress { display: block; width: 100%; }
</style>
