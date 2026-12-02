<script setup>
import { formatItemProfit as display, parseQuantityInput, quantityInputValue } from '../itemProfitFormat'
import { computed, defineAsyncComponent, onMounted, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { itemProfitReportsApi as api, itemProfitsApi } from '../itemProfitsApi'
import { useFinanceSession } from '../session'
import { errorMessage, normalizeAmountInput, today } from '../utils'
import FinanceModal from '../components/FinanceModal.vue'
import FieldErrors from '../components/FieldErrors.vue'
import Pagination from '../components/Pagination.vue'
import FinanceFilters from '../components/FinanceFilters.vue'
import FinanceAttachment from '../components/FinanceAttachment.vue'
import ItemProfitNavigation from '../components/ItemProfitNavigation.vue'
import ItemProfitCategorySelect from '../components/ItemProfitCategorySelect.vue'
import { normalizeArabic } from '../ocr/matching'

const route = useRoute(), router = useRouter(), session = useFinanceSession()
const can = permission => session.can(`item_profits.reports.${permission}`)
const report = ref(null), rows = ref([]), meta = ref(null), busy = ref(false), loading = ref(false)
const error = ref(''), errors = ref({}), notice = ref('')
const filters = reactive({ branch_uuid: '', status: '', from: '', to: '', q: '' })
const form = reactive({ branch_uuid: session.branches[0]?.uuid || '', source: 'الكاشير', external_reference: '', sales_from: today(), sales_to: today() })
const lines = ref([]), images = ref([]), files = ref([]), priced = ref(null), search = ref(''), items = ref([])
const newItem = ref(null), action = ref(null), aliasEditor = ref(null)
const showOcr = ref(false)
const ItemProfitOcr = defineAsyncComponent(() => import('../components/ItemProfitOcr.vue'))
const history = ref(null)
const creationKey = crypto.randomUUID()
const statusNames = { draft: 'مسودة', approved: 'معتمد', replaced: 'مستبدل', cancelled: 'ملغى' }
const eventNames = { review: 'حفظ المراجعة', approve: 'اعتماد', replace: 'استبدال', correct: 'فتح تصحيح', cancel: 'إلغاء' }
const fields = { quantity: 'الكمية', sales: 'المبيعات', cost: 'التكلفة', profit: 'صافي الربح', margin: 'الهامش' }
const isList = computed(() => route.path === '/item-profits/reports')
const isNew = computed(() => route.path.endsWith('/new'))
const editable = computed(() => report.value?.status === 'draft' && can('review'))
const canPhoto = computed(() => report.value?.status === 'draft' && (can('upload') || can('review')))
const payload = computed(() => ({
  sales_from: form.sales_from, sales_to: form.sales_to,
  lines: lines.value.map(({ position, item_uuid, quantity, excluded, extracted_name }) => ({
    position, item_uuid: item_uuid || null, quantity: quantity || null, excluded: !!excluded, extracted_name: extracted_name || null,
  })),
}))
const baseline = ref('')
const dirty = computed(() => editable.value && baseline.value !== JSON.stringify(payload.value))
const invalidQuantity = computed(() => lines.value.some(line => line.quantityDraft != null))
const totals = computed(() => priced.value?.totals ?? report.value?.totals)
const lineValues = computed(() => new Map((priced.value?.lines ?? report.value?.lines ?? []).map(line => [line.position, line])))
const usesCatalogBaseline = computed(() => lines.value.some(line => !line.excluded
  && lineValues.value.get(line.position)?.uses_catalog_baseline))
const unmatchedCount = computed(() => lines.value.filter(line => !line.excluded && !line.item_uuid).length)
const zeroQuantityCount = computed(() => lines.value.filter(line => !line.excluded && line.quantity != null && line.quantity !== '' && Number(line.quantity) === 0).length)
const hasZeroQuantity = line => line.quantity != null && line.quantity !== '' && Number(line.quantity) === 0
const hasRematchableLines = computed(() => lines.value.some(line => !line.excluded && !line.item_uuid && line.extracted_name?.trim()))
const priceFields = { sale_price: 'السعر', production_cost: 'تكلفة الإنتاج', sales: 'المبيعات', cost: 'التكلفة', profit: 'الربح' }
let timer, request, searchTimer, searchSequence = 0, disposed = false

function failure(e) {
  error.value = errorMessage(e)
  errors.value = e.response?.data?.errors || {}
}

async function list(page = 1) {
  loading.value = true
  error.value = ''
  try { const result = await api.list({ ...filters, page }); rows.value = result.data; meta.value = result }
  catch (e) { failure(e) }
  finally { loading.value = false }
}

function loadState(data) {
  report.value = data
  form.sales_from = data.sales_from
  form.sales_to = data.sales_to
  lines.value = (data.lines ?? []).map(line => ({ ...line, quantity: line.quantity ?? '' }))
  baseline.value = JSON.stringify(payload.value)
  priced.value = null
}

async function loadImages(data) {
  images.value.forEach(photo => URL.revokeObjectURL(photo.url))
  images.value = []
  for (const image of data.images) {
    const blob = await api.image(data.uuid, image.uuid)
    if (disposed) return
    images.value.push({ ...image, url: URL.createObjectURL(blob) })
  }
}

async function searchCatalog() {
  const id = ++searchSequence
  const result = await itemProfitsApi.list({ branch_uuid: report.value.branch_uuid, q: search.value, status: 'active' })
  if (id === searchSequence) items.value = result.data
}

async function loadDetail() {
  loading.value = true
  try {
    const data = await api.show(route.params.uuid)
    if (disposed) return
    loadState(data)
    if (editable.value && hasRematchableLines.value) await rematch(true)
    await Promise.all([loadImages(data), ...(editable.value ? [searchCatalog()] : [])])
  } catch (e) { failure(e) }
  finally { loading.value = false }
}

async function sendFiles(uuid) {
  while (files.value.length) {
    await api.upload(uuid, files.value[0])
    files.value = files.value.slice(1)
  }
}

async function create() {
  if (busy.value) return
  await save(async () => {
    const data = report.value ?? await api.create({ ...form, creation_key: creationKey })
    report.value = data
    await sendFiles(data.uuid)
    await router.replace(`/item-profits/reports/${data.uuid}`)
  })
}

async function save(callback) {
  if (busy.value) return
  busy.value = true
  error.value = ''; errors.value = {}; notice.value = ''
  try { await callback() }
  catch (e) { failure(e) }
  finally { busy.value = false }
}

async function rematch(automatic = false) {
  if (!editable.value || dirty.value || invalidQuantity.value || !hasRematchableLines.value) return
  await save(async () => {
    const data = await api.rematch(report.value.uuid, report.value.version)
    if (disposed) return
    loadState(data)
    if (data.rematched) notice.value = `أُعيدت مطابقة ${display(data.rematched, 'count')} من الأسطر.`
    else if (!automatic) notice.value = 'لم يُعثر على مطابقات جديدة في كتالوج الفرع.'
  })
}

function addLine() {
  const position = Math.max(0, ...lines.value.map(line => line.position)) + 1
  const row = { position, item_uuid: '', quantity: '', excluded: false, extracted_name: '' }
  lines.value.push(row)
  return lines.value[lines.value.length - 1]
}

function updateQuantity(line, event) {
  const input = event.currentTarget
  const value = parseQuantityInput(input.value)
  line.quantityDraft = value === null ? input.value : null
  if (value !== null) {
    line.quantity = value
    input.value = value
  }
}

function applyOcr(rows) {
  if (!editable.value || busy.value || loading.value) return false
  if (lines.value.length + rows.length > 250) {
    error.value = 'الحد الأقصى للتقرير 250 سطرًا. قلّل عدد الأسطر المحددة.'
    return false
  }
  for (const row of rows) {
    const line = addLine()
    line.extracted_name = row.name.slice(0, 240)
    line.quantity = row.quantity ?? ''
    line.item_uuid = row.item?.uuid ?? ''
    line.name = row.item?.name
    if (row.item && !items.value.some(item => item.uuid === row.item.uuid)) items.value.push(row.item)
  }
}

function openAlias(line) {
  error.value = ''; errors.value = {}
  aliasEditor.value = { line, name: line.extracted_name.trim().slice(0, 160) }
}

async function saveAlias() {
  const { line, name: alias } = aliasEditor.value
  if (!alias || !editable.value || !session.can('item_profits.catalog.manage')) return
  await save(async () => {
    let item = items.value.find(item => item.uuid === line.item_uuid)
    if (!item && line.name) {
      const result = await itemProfitsApi.list({ branch_uuid: report.value.branch_uuid, q: line.name, status: 'active' })
      item = result.data.find(item => item.uuid === line.item_uuid)
    }
    if (!item) {
      error.value = 'تعذّر تحميل الصنف المطابق. ابحث عنه ثم أعد المحاولة.'
      return
    }
    if ([item.name, ...item.aliases].some(name => normalizeArabic(name) === normalizeArabic(alias))) {
      aliasEditor.value = null
      notice.value = 'هذا الاسم مستخدم بالفعل في مطابقة الصنف.'
      return
    }
    const { name, category, aliases, sale_price, production_cost, is_active, version } = item
    const updated = await itemProfitsApi.save({ name, category, aliases: [...aliases, alias], sale_price, production_cost, is_active, version }, item.uuid)
    items.value = items.value.map(item => item.uuid === updated.uuid ? updated : item)
    aliasEditor.value = null
    notice.value = 'حُفظ الاسم البديل.'
  })
}

function openItem(row) {
  error.value = ''; errors.value = {}
  const cashierName = row?.extracted_name?.trim() || ''
  newItem.value = { row, name: (cashierName || search.value).slice(0, 160),
    alias: cashierName.length <= 160 ? cashierName : '', category: '', sale_price: '', production_cost: '' }
}

async function saveItem() {
  await save(async () => {
    const { row, alias, ...data } = newItem.value
    const aliases = alias && normalizeArabic(alias) !== normalizeArabic(data.name) ? [alias] : []
    const item = await itemProfitsApi.save({ ...data, branch_uuid: report.value.branch_uuid, aliases, is_active: true })
    items.value.unshift(item)
    const line = row ?? addLine()
    line.item_uuid = item.uuid
    line.name = item.name
    newItem.value = null
  })
}

watch(search, () => {
  clearTimeout(searchTimer)
  if (editable.value) searchTimer = setTimeout(() => searchCatalog().catch(failure), 250)
})
watch(payload, () => {
  clearTimeout(timer)
  request?.abort()
  priced.value = null
  if (!dirty.value) return
  timer = setTimeout(async () => {
    const controller = new AbortController()
    request = controller
    try {
      const result = await api.preview(report.value.uuid, payload.value.lines, controller.signal)
      if (!controller.signal.aborted) priced.value = result
    } catch (e) { if (!controller.signal.aborted) failure(e) }
  }, 600)
})

async function saveReview() {
  await save(async () => {
    loadState(await api.review(report.value.uuid, { ...payload.value, version: report.value.version }))
    notice.value = 'حُفظت المراجعة.'
  })
}

function openAction(kind) {
  error.value = ''; errors.value = {}
  action.value = { kind, reason: '', creation_key: crypto.randomUUID() }
}

async function applyAction() {
  await save(async () => {
    const { kind, reason, creation_key } = action.value
    const body = kind === 'approve' ? { overlap_reason: reason || null } : { reason, ...(kind === 'correct' ? { creation_key } : {}) }
    const data = await api.action(report.value.uuid, kind, { ...body, version: report.value.version })
    action.value = null
    if (kind === 'correct') await router.push(`/item-profits/reports/${data.uuid}`)
    else loadState(data)
  })
}

onMounted(() => { if (isList.value) list(); else if (!isNew.value) loadDetail() })
onUnmounted(() => {
  disposed = true
  clearTimeout(timer); clearTimeout(searchTimer); request?.abort()
  for (const item of images.value) URL.revokeObjectURL(item.url)
})
</script>

<template>
  <div class="page-intro">
    <div><h2>{{ isList ? 'التقارير المحفوظة' : isNew ? 'إضافة تقرير الكاشير' : report ? statusNames[report.status] : 'تقرير المبيعات' }}</h2>
    <p class="muted">أرباح تقديرية وفق الأسعار والتكاليف المحفوظة.</p></div>
    <RouterLink v-if="isList && can('upload')" class="item-profit-action" to="/item-profits/reports/new"><FinanceIcon name="plus" />إضافة تقرير بالصور</RouterLink>
    <RouterLink v-if="!isList" class="item-profit-action" to="/item-profits/reports"><FinanceIcon name="history" />التقارير المحفوظة</RouterLink>
  </div>
  <ItemProfitNavigation />
  <p v-if="error && !action && !newItem && !aliasEditor" class="notice danger" role="alert">{{ error }}</p>
  <FieldErrors v-if="!action && !newItem && !aliasEditor" :errors="errors" />
  <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
  <p v-if="loading" role="status">جارٍ التحميل…</p>
  <template v-if="isList">
    <FinanceFilters :model-value="filters" title="تصفية التقارير" collapsible :busy="loading" @apply="list()">
      <label>الفرع<select v-model="filters.branch_uuid"><option value="">كل الفروع المتاحة</option><option v-for="branch in session.branches" :key="branch.uuid" :value="branch.uuid">{{ branch.name }}</option></select></label>
      <label>من<input v-model="filters.from" type="date"></label><label>إلى<input v-model="filters.to" type="date"></label>
      <label>الحالة<select v-model="filters.status"><option value="">الكل</option><option v-for="(label, status) in statusNames" :key="status" :value="status">{{ label }}</option></select></label>
      <label>رقم التقرير أو المصدر<input v-model.trim="filters.q" maxlength="160"></label>
    </FinanceFilters>
    <p v-if="!loading && !rows.length" class="empty">لا توجد تقارير مطابقة.</p>
    <div v-else class="table-wrap finance-responsive-wrap"><table class="finance-responsive-table item-profit-table" aria-label="تقارير الأصناف">
      <thead><tr><th>التاريخ والفرع</th><th>الحالة</th><th>الأصناف</th><th v-for="(label, key) in fields" :key="key">{{ label }}</th><th>المعتمِد</th></tr></thead>
      <tbody><tr v-for="row in rows" :key="row.uuid">
        <td><span class="finance-cell-label">التاريخ والفرع</span><div class="finance-cell-value"><RouterLink :to="`/item-profits/reports/${row.uuid}`"><bdi>{{ row.sales_from }}<template v-if="row.sales_to !== row.sales_from"> – {{ row.sales_to }}</template></bdi></RouterLink><small>{{ row.branch }} · {{ row.external_reference || (row.source === 'cashier-xlsx' ? 'ملف الكاشير XLSX' : row.source) }}</small></div></td>
        <td><span class="finance-cell-label">الحالة</span><span class="finance-cell-value"><span class="badge" :class="row.status === 'approved' ? 'approved' : 'draft'">{{ statusNames[row.status] }}</span></span></td>
        <td><span class="finance-cell-label">الأصناف</span><bdi class="finance-cell-value">{{ display(row.totals?.items, 'count') }}</bdi></td>
        <td v-for="(label, key) in fields" :key="key"><span class="finance-cell-label">{{ label }}</span><bdi class="finance-cell-value" :class="{ negative: Number(row.totals?.[key]) < 0 }">{{ display(row.totals?.[key], key) }}</bdi></td>
        <td><span class="finance-cell-label">المعتمِد</span><span class="finance-cell-value">{{ row.approved_by || '—' }}</span></td>
      </tr></tbody>
    </table></div>
    <Pagination :meta="meta" :busy="loading" @page="list" />
  </template>
  <form v-else-if="isNew" class="card report-panel" @submit.prevent="create">
    <div class="form-grid">
      <label>الفرع<select v-model="form.branch_uuid" :disabled="!!report" required><option v-for="branch in session.branches" :key="branch.uuid" :value="branch.uuid">{{ branch.name }}</option></select></label>
      <label>المصدر<input v-model.trim="form.source" maxlength="80" :disabled="!!report" required></label>
      <label>رقم تقرير الكاشير، اختياري<input v-model.trim="form.external_reference" maxlength="160" :disabled="!!report"></label>
      <label>بداية المبيعات<input v-model="form.sales_from" type="date" :max="today()" :disabled="!!report" required></label>
      <label>نهاية المبيعات<input v-model="form.sales_to" type="date" :min="form.sales_from" :max="today()" :disabled="!!report" required></label>
    </div>
    <FinanceAttachment v-model="files" report-images :busy="busy" />
    <div class="actions report-submit"><button class="primary" :disabled="busy || !form.branch_uuid"><FinanceIcon name="badge-check" />حفظ المسودة</button>
      <RouterLink v-if="report" class="item-profit-action" :to="`/item-profits/reports/${report.uuid}`">فتح المسودة المحفوظة</RouterLink></div>
  </form>
  <template v-else-if="report">
    <div class="report-layout" :class="{ 'workbook-report': report.source === 'cashier-xlsx' && !images.length }">
      <section v-if="report.source !== 'cashier-xlsx' || images.length" class="card report-panel">
        <h3>صور التقرير الأصلية</h3>
        <p v-if="!images.length">لا توجد صور مرفقة.</p>
        <figure v-for="photo in images" :key="photo.uuid"><a :href="photo.url" target="_blank" rel="noopener"><img :src="photo.url" alt="صفحة من تقرير الكاشير"></a>
          <button v-if="canPhoto && photo.can_exclude" :disabled="busy" @click="save(async () => { await api.excludeImage(report.uuid, photo.uuid); await loadImages(await api.show(report.uuid)) })">استبعاد الصفحة</button>
        </figure>
        <template v-if="canPhoto">
          <FinanceAttachment v-model="files" report-images :busy="busy" />
          <div v-if="files.length" class="actions report-submit"><button type="button" class="primary" :disabled="busy" @click="save(async () => { await sendFiles(report.uuid); await loadImages(await api.show(report.uuid)) })"><FinanceIcon name="upload" />رفع الصور</button></div>
        </template>
      </section>
      <section class="card report-panel">
        <h3>{{ report.branch }} · {{ report.external_reference || (report.source === 'cashier-xlsx' ? 'ملف الكاشير XLSX' : report.source) }}</h3>
        <p v-if="report.cashier_printed_at" class="muted">وقت طباعة تقرير الكاشير <bdi>{{ report.cashier_printed_at }}</bdi></p>
        <div class="form-grid"><label>بداية المبيعات<input v-model="form.sales_from" type="date" :disabled="!editable || busy || loading" required></label><label>نهاية المبيعات<input v-model="form.sales_to" type="date" :disabled="!editable || busy || loading" :min="form.sales_from" :max="today()" required></label></div>
        <div v-if="report.warnings?.length" class="notice" role="status">
          توجد تقارير معتمدة متداخلة أو مشابهة. يتطلب الاعتماد سببًا موثقًا.
          <ul><li v-for="warning in report.warnings" :key="warning.uuid"><RouterLink :to="`/item-profits/reports/${warning.uuid}`">{{ warning.sales_from }} – {{ warning.sales_to }}</RouterLink></li></ul>
        </div>
        <div v-if="editable" class="report-toolbar">
          <input v-model.trim="search" type="search" maxlength="160" aria-label="بحث سريع عن الأصناف" placeholder="اسم الصنف أو اسم الكاشير">
          <button type="button" aria-label="إضافة سطر" title="إضافة سطر" :disabled="busy || loading" @click="addLine()"><FinanceIcon name="plus" /><span>إضافة سطر</span></button>
          <button v-if="session.can('item_profits.catalog.manage')" type="button" aria-label="إضافة صنف جديد" title="إضافة صنف جديد" :disabled="busy || loading" @click="openItem(null)"><FinanceIcon name="tags" /><span>إضافة صنف جديد</span></button>
        </div>
        <button v-if="editable && images.length && !showOcr" type="button" @click="showOcr = true">قراءة صور الكاشير تلقائيًا</button>
        <ItemProfitOcr v-if="editable && showOcr" :key="report.uuid" :photos="images" :branch="report.branch_uuid" :apply="applyOcr" />
        <div class="review-workspace">
        <div v-if="report.lines" class="table-wrap cashier-line-table" tabindex="0" role="region" aria-label="مراجعة أسطر التقرير">
          <table aria-label="أسطر مراجعة التقرير">
          <thead><tr><th>اسم الصنف</th><th>الكمية</th><th>السعر</th><th>تكلفة الإنتاج</th><th>المبيعات</th><th>التكلفة</th><th>الربح</th><th>الحالة</th></tr></thead>
          <tbody><tr v-for="line in lines" :key="line.position" :class="{ 'unmatched-line': !line.item_uuid && !line.excluded, 'zero-quantity-line': hasZeroQuantity(line) && !line.excluded }">
            <td>
              <span class="finance-cell-label">الصنف</span><div class="finance-cell-value line-controls">
              <template v-if="editable">
                <input v-if="line.extracted_unit == null" v-model.trim="line.extracted_name" :disabled="busy || loading" maxlength="240" aria-label="اسم الكاشير" placeholder="اسم الكاشير">
                <span v-else>{{ line.extracted_name }}</span>
                <small v-if="line.extracted_quantity != null">الكمية المستخرجة <bdi>{{ display(line.extracted_quantity, 'quantity') }}</bdi></small>
                <select v-model="line.item_uuid" :disabled="busy || loading" aria-label="الصنف المطابق" @change="line.name = items.find(item => item.uuid === line.item_uuid)?.name">
                  <option value="">اختر الصنف</option>
                  <option v-if="line.item_uuid && !items.some(item => item.uuid === line.item_uuid)" :value="line.item_uuid">{{ line.name }}</option>
                  <option v-for="item in items" :key="item.uuid" :value="item.uuid">{{ item.name }}</option>
                </select>
                <div v-if="session.can('item_profits.catalog.manage')" class="actions">
                  <button v-if="!line.item_uuid" type="button" :disabled="busy" @click="openItem(line)">تعريف الصنف</button>
                  <button v-else-if="line.extracted_name" type="button" :disabled="busy" @click="openAlias(line)">حفظ اسم بديل</button>
                </div>
              </template>
              <template v-else>{{ line.name || line.extracted_name || '—' }}</template>
              </div>
            </td>
            <td><div class="finance-cell-value">
              <input v-if="editable" :value="line.quantityDraft ?? quantityInputValue(line.quantity)" :disabled="busy || loading" dir="ltr" inputmode="numeric" aria-label="الكمية المباعة"
                :aria-invalid="line.quantityDraft != null || undefined" :aria-describedby="line.quantityDraft != null ? 'quantity-error-' + line.position : undefined" @input="updateQuantity(line, $event)">
              <bdi v-else>{{ display(line.quantity, 'quantity') }}</bdi>
              <small v-if="line.quantityDraft != null" :id="'quantity-error-' + line.position" role="alert">أدخل عددًا صحيحًا موجبًا (حتى 10 أرقام).</small>
              <small v-if="line.extracted_unit">الوحدة <bdi>{{ line.extracted_unit }}</bdi></small>
            </div></td>
            <td v-for="(label, key) in priceFields" :key="key" :class="{ negative: Number(lineValues.get(line.position)?.[key]) < 0 }"><span class="finance-cell-label">{{ label }}</span><bdi class="finance-cell-value">{{ display(lineValues.get(line.position)?.[key], key) }}</bdi></td>
            <td>
              <span class="badge" :class="line.excluded ? 'excluded-line' : line.item_uuid ? 'approved' : 'draft'">{{ line.excluded ? 'مستبعد' : line.item_uuid ? 'مطابق' : 'غير معرّف' }}</span>
              <span v-if="hasZeroQuantity(line) && !line.excluded" class="badge zero-quantity-badge" role="status">كمية صفرية · راجع السطر</span>
              <label v-if="editable" class="check"><input v-model="line.excluded" :disabled="busy || loading" type="checkbox"> استبعاد</label>
            </td>
          </tr></tbody>
        </table></div>
        <div class="review-summary">
          <p v-if="usesCatalogBaseline" class="review-feedback" role="status">سبق تاريخ التقرير تسجيل بعض الأسعار أو التكاليف. استُخدم أول سعر أو تكلفة مسجّلة لكل قيمة غير متاحة في تاريخ التقرير.</p>
          <p v-if="zeroQuantityCount" class="review-feedback zero-quantity-feedback" role="status">يوجد <bdi>{{ display(zeroQuantityCount, 'count') }}</bdi> من أصناف الكاشير بكمية صفرية. راجع الاسم واستبعد السطر إذا لم يُبع الصنف؛ لن يُعتمد التقرير قبل حسمه.</p>
          <dl v-if="totals" class="report-totals"><div v-for="(label, key) in fields" :key="key"><dt>{{ label }}</dt><dd :class="{ negative: Number(totals[key]) < 0 }"><bdi>{{ display(totals[key], key) }}</bdi></dd></div></dl>
          <p v-if="unmatchedCount" class="review-feedback" role="status">أصناف غير معرّفة <bdi>{{ display(unmatchedCount, 'count') }}</bdi></p>
          <p v-else-if="editable && totals && !totals.complete" class="review-feedback">الإجماليات جزئية. راجع الكميات والأسطر المشمولة.</p>
          <p v-if="editable && hasRematchableLines && dirty" class="review-feedback">احفظ تعديلات المراجعة قبل إعادة المطابقة.</p>
          <div class="actions">
          <button v-if="editable" type="button" :disabled="busy || loading || dirty || invalidQuantity || !hasRematchableLines" @click="rematch()">إعادة مطابقة الأصناف</button>
          <button v-if="editable" class="primary" type="button" :disabled="busy || !dirty || invalidQuantity" @click="saveReview"><FinanceIcon name="badge-check" />حفظ المراجعة</button>
          <button v-if="report.status === 'draft' && can('approve')" type="button" :disabled="busy || dirty || invalidQuantity || !report.totals?.complete" @click="openAction('approve')"><FinanceIcon name="badge-check" />اعتماد التقرير</button>
          <button v-if="report.status === 'approved' && can('correct')" type="button" :disabled="busy" @click="openAction('correct')"><FinanceIcon name="pencil" />إنشاء نسخة تصحيح</button>
          <button v-if="['draft', 'approved'].includes(report.status) && can('correct')" type="button" :disabled="busy" @click="openAction('cancel')"><FinanceIcon name="x" />إلغاء التقرير</button>
          </div>
        </div>
        </div>
        <p v-if="report.replaces"><RouterLink :to="`/item-profits/reports/${report.replaces}`">النسخة السابقة</RouterLink></p>
        <p v-for="revision in report.revisions" :key="revision.uuid"><RouterLink :to="`/item-profits/reports/${revision.uuid}`">نسخة تصحيح · {{ statusNames[revision.status] }}</RouterLink></p>
        <details v-if="report.events?.length"><summary>سجل الاعتماد والتغييرات</summary>
          <ul><li v-for="event in report.events" :key="event.id">{{ eventNames[event.action] }} · {{ event.actor }} · {{ event.created_at }} <strong v-if="event.reason">· {{ event.reason }}</strong> <button type="button" @click="history = event">القيم الموثقة</button></li></ul>
        </details>
      </section>
    </div>
  </template>
  <FinanceModal v-if="newItem" title="تعريف صنف جديد" :busy="busy" @close="newItem = null">
    <form @submit.prevent="saveItem"><div class="modal-body">
      <p v-if="error" role="alert">{{ error }}</p><FieldErrors :errors="errors" />
      <label>الاسم<input v-model.trim="newItem.name" required maxlength="160"></label>
      <label>اسم الكاشير (اختياري)<input v-model.trim="newItem.alias" maxlength="160"></label>
      <label>التصنيف<ItemProfitCategorySelect v-model="newItem.category" :branch="report.branch_uuid" :disabled="busy" /></label>
      <label>السعر<input :value="newItem.sale_price" inputmode="decimal" required @input="newItem.sale_price = normalizeAmountInput($event)"></label>
      <label>التكلفة<input :value="newItem.production_cost" inputmode="decimal" required @input="newItem.production_cost = normalizeAmountInput($event)"></label>
    </div><div class="modal-actions"><button class="primary" :disabled="busy">حفظ وربط الصنف</button></div></form>
  </FinanceModal>
  <FinanceModal v-if="aliasEditor" title="حفظ اسم بديل" :busy="busy" @close="aliasEditor = null">
    <form @submit.prevent="saveAlias"><div class="modal-body">
      <p v-if="error" class="notice danger" role="alert">{{ error }}</p><FieldErrors :errors="errors" />
      <p>الصنف المطابق <strong>{{ aliasEditor.line.name }}</strong></p>
      <label>اسم الكاشير<input v-model.trim="aliasEditor.name" required maxlength="160"></label>
    </div><div class="modal-actions"><button class="primary" :disabled="busy">حفظ الاسم البديل</button></div></form>
  </FinanceModal>
  <FinanceModal v-if="action" :title="eventNames[action.kind]" :busy="busy" @close="action = null">
    <form @submit.prevent="applyAction"><div class="modal-body">
      <p v-if="error" role="alert">{{ error }}</p><FieldErrors :errors="errors" />
      <p v-if="action.kind === 'approve'">هل أنت متأكد من اعتماد هذا التقرير؟</p>
      <p v-if="action.kind === 'correct'">تبقى النسخة الحالية محتسبة حتى اعتماد التصحيح.</p>
      <p v-if="action.kind === 'cancel'">يبقى التقرير محفوظًا ويُستبعد من الأرباح.</p>
      <label v-if="action.kind !== 'approve' || report.warnings?.length || errors.overlap_reason">السبب<textarea v-model.trim="action.reason" minlength="5" maxlength="2000" required /></label>
    </div><div class="modal-actions"><button class="primary" :disabled="busy">تأكيد</button></div></form>
  </FinanceModal>
  <FinanceModal v-if="history" title="القيم الموثقة" @close="history = null">
    <div class="modal-body"><p>قبل: {{ statusNames[history.before?.status] || history.before?.report || '—' }} · <bdi>{{ display(history.before?.totals?.profit) }}</bdi></p>
      <p>بعد: {{ statusNames[history.after?.status] || '—' }} · <bdi>{{ display(history.after?.totals?.profit) }}</bdi></p>
      <section v-for="(snapshot, label) in { 'الأسطر السابقة': history.before, 'الأسطر الجديدة': history.after }" :key="label">
        <template v-if="snapshot?.lines"><h3>{{ label }}</h3><p>{{ snapshot.sales_from }} – {{ snapshot.sales_to }}</p>
          <ul><li v-for="line in snapshot.lines" :key="line.position">{{ line.name || line.extracted_name }} · <bdi>{{ display(line.quantity, 'quantity') }}</bdi> · <bdi>{{ display(line.sale_price) }}</bdi> · <bdi>{{ display(line.production_cost) }}</bdi> <small v-if="line.excluded">(مستبعد)</small></li></ul>
        </template>
      </section>
    </div>
  </FinanceModal>
</template>

<style scoped>
.report-layout { display: grid; grid-template-columns: minmax(13rem, 1fr) minmax(0, 3fr); gap: .75rem; align-items: start; }
.report-layout.workbook-report { grid-template-columns: minmax(0, 1fr); }
.report-panel { padding: .85rem; min-width: 0; }
.report-panel figure { margin: .6rem 0; }
.report-panel img { display: block; max-width: 100%; max-height: 30rem; object-fit: contain; }
.report-submit { margin-block-start: .75rem; }
.report-toolbar { display: flex; align-items: center; gap: .5rem; margin-block: .65rem; }
.report-toolbar input { flex: 1; min-inline-size: 0; block-size: 44px; }
.report-toolbar button {
  display: inline-flex; align-items: center; justify-content: center; gap: .375rem;
  flex: none; block-size: 44px; white-space: nowrap; padding: 0 .75rem; font-size: 13px;
}
.review-workspace { margin-block: .75rem; border: 1px solid var(--line); border-radius: 10px; }
.cashier-line-table { max-block-size: min(52dvh, 36rem); overflow: auto; }
.cashier-line-table th { position: sticky; inset-block-start: 0; z-index: 1; box-shadow: 0 1px var(--line); }
.cashier-line-table td, .cashier-line-table th { padding: .4rem .55rem; }
.cashier-line-table td { vertical-align: top; }
.cashier-line-table td:first-child { min-inline-size: 12rem; }
.cashier-line-table td:nth-child(2) input { inline-size: 5.5rem; }
.cashier-line-table .finance-cell-label { display: none; }
.cashier-line-table .check { margin-block: .3rem 0; }
.cashier-line-table .unmatched-line td { background: #fff9ed; }
.cashier-line-table .zero-quantity-line td { background: #fff3e8; }
.excluded-line { color: var(--muted); background: #f3efeb; }
.zero-quantity-badge, .zero-quantity-feedback { color: #8a4315; background: #fff0df; }
.line-controls { display: grid; gap: .25rem; white-space: normal; overflow-wrap: anywhere; }
.line-controls input, .line-controls select, .cashier-line-table td:nth-child(2) input {
  min-height: 34px; padding: .3rem .45rem; font-size: 13px;
}
.review-summary { display: grid; gap: .4rem; padding: .55rem; border-block-start: 1px solid var(--line); }
.review-feedback { color: var(--primary); font-size: 12px; }
.report-totals { display: grid; grid-template-columns: repeat(auto-fit, minmax(5.25rem, 1fr)); gap: .35rem; margin: 0; font-size: 12px; }
.report-totals > div { background: #f8f0e8; border-radius: 6px; padding: .3rem .45rem; min-width: 0; overflow-wrap: anywhere; }
.report-totals dd { margin: 0; font-weight: 700; }
@media (max-width: 760px) { .report-layout { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 600px) {
  .report-toolbar { gap: .375rem; }
  .report-toolbar input { padding-inline: .5rem; font-size: 13px; }
  .report-toolbar button { inline-size: 44px; padding: 0; }
  .report-toolbar button span { display: none; }
  .report-panel { padding: .65rem; }
  .cashier-line-table td:first-child { min-inline-size: 10rem; }
  .line-controls input, .line-controls select, .cashier-line-table td:nth-child(2) input { min-height: 44px; }
  .line-controls button, .review-summary button { min-height: 44px; }
}
</style>
