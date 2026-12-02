<script setup>
import { onUnmounted, ref } from 'vue'
import { itemProfitsApi } from '../itemProfitsApi'
import { errorMessage } from '../utils'
import { cashierColumns } from '../ocr/geometry'
import { matchItem } from '../ocr/matching'
import { parseQuantityInput, quantityInputValue } from '../itemProfitFormat'

const props = defineProps({ photos: Array, branch: String, apply: Function })
const running = ref(false), status = ref(''), progress = ref(0), error = ref('')
const rows = ref([]), layouts = ref({}), editing = ref(null), corners = ref([])
let operation, catalog = []

function updateName(row, value) {
  row.name = value.trim()
  const { item, suggestions } = matchItem(row.name, catalog)
  Object.assign(row, { item, suggestions, matchType: item ? 'exact' : suggestions.length ? 'suggested' : 'unknown' })
}

function updateQuantity(row, event) {
  const input = event.currentTarget
  const value = parseQuantityInput(input.value)
  row.quantityDraft = value === null ? input.value : null
  if (value !== null) {
    row.quantity = value || null
    row.quantityReview = !value
    input.value = value
  }
}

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
    catalog = []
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
        results.push({ ...row, page: index + 1, item, suggestions, selected: false,
          matchType: item ? 'exact' : suggestions.length ? 'suggested' : 'unknown' })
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
            <td>
              <img class="cell-crop" :src="row.nameCrop" alt="قصاصة الاسم من الصورة الأصلية">
              <input :value="row.name" type="text" maxlength="240" aria-label="الاسم المقروء" @change="updateName(row, $event.target.value)">
              <small v-if="!row.name" class="review">سطر غير مقروء</small>
              <small v-else-if="row.uncertain" class="review">تحقق من القراءة</small>
            </td>
            <td>
              <img class="cell-crop quantity-crop" :src="row.quantityCrop" alt="قصاصة الكمية من الصورة الأصلية">
              <input :value="row.quantityDraft ?? quantityInputValue(row.quantity)" inputmode="numeric" dir="ltr" aria-label="الكمية المقروءة"
                :aria-invalid="row.quantityDraft != null || undefined" :aria-describedby="row.quantityDraft != null ? 'ocr-quantity-error-' + index : undefined" @input="updateQuantity(row, $event)">
              <small v-if="row.quantityDraft != null" :id="'ocr-quantity-error-' + index" class="review" role="alert">أدخل عددًا صحيحًا موجبًا (حتى 10 أرقام).</small>
              <small v-else-if="row.quantityReview" class="review">كمية تحتاج مراجعة</small>
            </td>
            <td>
              <span v-if="row.matchType === 'exact'" class="exact">مطابقة دقيقة · {{ row.item.name }}</span>
              <template v-else-if="row.suggestions.length">
                <small>مطابقة مقترحة</small>
                <select :value="row.item?.uuid ?? ''" aria-label="اقتراحات المطابقة"
                  @change="row.item = row.suggestions.find(item => item.uuid === $event.target.value)">
                  <option value="">اختر مطابقة مقترحة</option>
                  <option v-for="item in row.suggestions" :key="item.uuid" :value="item.uuid">{{ item.name }}</option>
                </select>
              </template>
              <span v-else>صنف غير معروف</span>
            </td>
          </tr>
        </tbody>
      </table>
      <button type="button" :disabled="running || !rows.some(row => row.selected) || rows.some(row => row.selected && row.quantityDraft != null)" @click="apply">إضافة المحدد إلى المراجعة</button>
    </div>
  </section>
</template>

<style scoped>
.ocr { margin-block: 1rem; min-width: 0; max-width: 100%; }
.ocr button { margin: .25rem; }
.ocr-table { overflow-x: auto; max-width: 100%; }
.ocr img { display: block; max-width: min(100%, 36rem); cursor: crosshair; }
.ocr .cell-crop { width: min(100%, 18rem); min-height: 1.75rem; object-fit: contain; cursor: auto; margin-block-end: .3rem; }
.ocr .quantity-crop, .ocr input[inputmode] { max-width: 7rem; }
.ocr .review { display: block; color: #864300; font-weight: 700; }
.ocr .exact { color: #19633a; }
progress { display: block; width: 100%; }
@media (max-width: 760px) {
  .ocr-table table, .ocr-table tbody, .ocr-table tr, .ocr-table td { display: block; width: 100%; min-width: 0; }
  .ocr-table thead { position: absolute; width: 1px; height: 1px; padding: 0; overflow: hidden; clip-path: inset(50%); }
  .ocr-table tr { border: 1px solid #ddd; margin-block: .5rem; border-radius: .4rem; }
  .ocr-table td { white-space: normal; padding: .35rem .65rem; }
}
</style>
