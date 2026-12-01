<script setup>
import { formatItemProfit as display } from '../itemProfitFormat'
import { computed, onMounted, reactive, ref } from 'vue'
import { itemProfitsApi } from '../itemProfitsApi'
import { useFinanceSession } from '../session'
import { errorMessage, normalizeAmountInput } from '../utils'
import FinanceModal from '../components/FinanceModal.vue'
import FieldErrors from '../components/FieldErrors.vue'
import Pagination from '../components/Pagination.vue'
import ItemProfitCategorySelect from '../components/ItemProfitCategorySelect.vue'
import FinanceFilters from '../components/FinanceFilters.vue'
import ItemProfitNavigation from '../components/ItemProfitNavigation.vue'
import { normalizeArabic } from '../ocr/matching'

const session = useFinanceSession()
const canEdit = computed(() => session.can('item_profits.catalog.manage'))
const filters = reactive({ branch_uuid: session.branches[0]?.uuid || '', q: '', category: '', status: '', sort: 'name', direction: 'asc' })
const rows = ref([]), meta = ref(null), loading = ref(false), busy = ref(false), error = ref(''), notice = ref('')
const editor = ref(false), selected = ref(null), form = reactive({}), errors = ref({}), editError = ref('')
const history = ref(null), historyRow = ref(null), historyError = ref(''), historyLoading = ref(false)
let sequence = 0

async function load(page = 1) {
  if (!filters.branch_uuid) return
  const request = ++sequence
  loading.value = true
  error.value = ''
  try {
    const { category, ...search } = filters
    const result = await itemProfitsApi.list({ ...search, page, ...(category === 'unclassified'
      ? { uncategorized: 1 } : category ? { category: category.slice(1) } : {}) })
    if (request === sequence) { rows.value = result.data; meta.value = result }
  } catch (failure) {
    if (request === sequence) { error.value = errorMessage(failure); rows.value = []; meta.value = null }
  } finally {
    if (request === sequence) loading.value = false
  }
}

function open(row = null) {
  selected.value = row
  editError.value = ''
  errors.value = {}
  Object.assign(form, { branch_uuid: filters.branch_uuid, name: row?.name || '', category: row?.category || '',
    aliases: row?.aliases.join('\n') || '', sale_price: row?.sale_price ?? '', production_cost: row?.production_cost ?? '',
    is_active: row?.is_active ?? true, reason: '' })
  editor.value = true
}

async function save() {
  if (busy.value || !canEdit.value) return
  busy.value = true
  editError.value = ''
  errors.value = {}
  const { branch_uuid, ...values } = form
  const entered = [...new Set(values.aliases.split(/\r?\n/).map(name => name.trim()).filter(Boolean))]
  const retained = entered.filter(name => selected.value?.aliases.includes(name))
  const keys = new Set([values.name, ...retained].map(normalizeArabic))
  const aliases = entered.filter(name => {
    if (retained.includes(name)) return true
    const key = normalizeArabic(name)
    if (keys.has(key)) return false
    keys.add(key)
    return true
  })
  const body = { ...values, aliases,
    ...(selected.value ? { version: selected.value.version } : { branch_uuid }) }
  try {
    await itemProfitsApi.save(body, selected.value?.uuid)
    editor.value = false
    notice.value = 'تم حفظ الصنف.'
    await load(meta.value?.current_page || 1)
  } catch (failure) {
    editError.value = errorMessage(failure)
    errors.value = failure.response?.data?.errors || {}
  } finally {
    busy.value = false
  }
}

async function loadHistory(row, field, page) {
  if (historyLoading.value) return
  if (historyRow.value?.uuid !== row.uuid) history.value = null
  historyRow.value = row
  historyError.value = ''
  historyLoading.value = true
  try {
    history.value = await itemProfitsApi.history(row.uuid, {
      sale_price_page: field === 'sale_price' ? page : history.value?.sale_price?.current_page,
      production_cost_page: field === 'production_cost' ? page : history.value?.production_cost?.current_page,
    })
  } catch (failure) {
    historyError.value = errorMessage(failure)
  } finally {
    historyLoading.value = false
  }
}

const historyLabels = { sale_price: 'أسعار البيع', production_cost: 'تكاليف الإنتاج' }
const formatDate = value => new Intl.DateTimeFormat('ar-SA-u-ca-gregory', { dateStyle: 'short', timeStyle: 'short', timeZone: 'Asia/Riyadh' }).format(new Date(value.replace(' ', 'T') + 'Z'))
onMounted(load)
</script>

<template>
  <div class="page-intro">
    <div><h2>الأصناف والأسعار والتكاليف</h2><p class="muted">يُحسب ربح الصنف من سعر البيع ناقص تكلفة الإنتاج.</p></div>
    <button v-if="canEdit" class="primary" type="button" :disabled="!filters.branch_uuid || loading" @click="open()"><FinanceIcon name="plus" />إضافة صنف</button>
  </div>
  <ItemProfitNavigation />
  <FinanceFilters v-if="session.branches.length" :model-value="filters" title="تصفية الأصناف" collapsible :busy="loading" @apply="load()">
    <label>الفرع<select v-model="filters.branch_uuid" @change="filters.category = ''; load()"><option v-for="branch in session.branches" :key="branch.uuid" :value="branch.uuid">{{ branch.name }}</option></select></label>
    <label>بحث<input v-model.trim="filters.q" maxlength="160" placeholder="اسم الصنف أو اسم الكاشير"></label>
    <label>التصنيف<ItemProfitCategorySelect v-model="filters.category" :branch="filters.branch_uuid" filter /></label>
    <label>الحالة<select v-model="filters.status"><option value="">الكل</option><option value="active">نشط</option><option value="inactive">غير نشط</option></select></label>
    <label>الترتيب<select v-model="filters.sort"><option value="name">الاسم</option><option value="updated_at">آخر تعديل</option><option value="sale_price">سعر البيع</option><option value="production_cost">تكلفة الإنتاج</option></select></label>
    <label>الاتجاه<select v-model="filters.direction"><option value="asc">تصاعدي</option><option value="desc">تنازلي</option></select></label>
  </FinanceFilters>
  <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
  <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
  <section class="card" :aria-busy="loading">
    <div v-if="loading" class="loading" role="status">جارٍ تحميل الأصناف…</div>
    <div v-else-if="!rows.length && !error" class="empty">{{ session.branches.length ? 'لا توجد أصناف مطابقة.' : 'لا توجد فروع مصرح بها لهذا الحساب.' }}</div>
    <div v-else-if="rows.length" class="table-wrap finance-responsive-wrap">
      <table class="finance-responsive-table item-profit-table" aria-label="أصناف الأرباح">
        <thead><tr><th>الصنف</th><th>سعر البيع</th><th>تكلفة الإنتاج</th><th>ربح الصنف</th><th>الهامش</th><th>الحالة</th><th>آخر تعديل</th><th>الإجراءات</th></tr></thead>
        <tbody>
          <tr v-for="row in rows" :key="row.uuid">
            <td><span class="finance-cell-label">الصنف</span><div class="finance-cell-value">{{ row.name }}<small>{{ row.category }}</small><small v-if="row.aliases.length">{{ row.aliases.join('، ') }}</small></div></td>
            <td><span class="finance-cell-label">البيع</span><bdi class="finance-cell-value money">{{ display(row.sale_price) }}</bdi></td>
            <td><span class="finance-cell-label">التكلفة</span><bdi class="finance-cell-value">{{ display(row.production_cost) }}</bdi></td>
            <td><span class="finance-cell-label">الربح</span><bdi class="finance-cell-value money" :class="{ negative: Number(row.unit_profit) < 0 }">{{ display(row.unit_profit) }}</bdi></td>
            <td><span class="finance-cell-label">الهامش</span><bdi class="finance-cell-value">{{ row.margin === null ? 'غير قابل للحساب' : display(row.margin, 'margin') }}</bdi></td>
            <td><span class="finance-cell-label">الحالة</span><span class="finance-cell-value"><span class="badge" :class="row.is_active ? 'approved' : 'draft'">{{ row.is_active ? 'نشط' : 'غير نشط' }}</span></span></td>
            <td><span class="finance-cell-label">آخر تعديل</span><span class="finance-cell-value">{{ formatDate(row.updated_at) }}</span></td>
            <td><div class="actions"><button v-if="canEdit" type="button" @click="open(row)">تعديل</button><button type="button" @click="loadHistory(row)">سجل الأسعار والتكاليف</button></div></td>
          </tr>
        </tbody>
      </table>
    </div>
    <Pagination :meta="meta" :busy="loading" @page="load" />
  </section>
  <FinanceModal v-if="editor" :title="selected ? 'تعديل الصنف' : 'إضافة صنف'" :busy="busy" @close="editor = false">
    <form @submit.prevent="save">
      <div class="modal-body">
        <p v-if="editError" class="notice danger" role="alert">{{ editError }}</p>
        <FieldErrors :errors="errors" />
        <div class="form-grid">
          <label>اسم الصنف<input v-model.trim="form.name" required maxlength="160"></label>
          <label>التصنيف<ItemProfitCategorySelect v-model="form.category" :branch="form.branch_uuid" :original="selected?.category" :disabled="busy" /></label>
          <label>سعر البيع (ر.س)<input :value="form.sale_price" dir="ltr" inputmode="decimal" required @input="form.sale_price = normalizeAmountInput($event)"></label>
          <label>تكلفة الإنتاج (ر.س)<input :value="form.production_cost" dir="ltr" inputmode="decimal" required @input="form.production_cost = normalizeAmountInput($event)"></label>
          <label>حالة الصنف<select v-model="form.is_active"><option :value="true">نشط</option><option :value="false">غير نشط</option></select></label>
        </div>
        <label>أسماء الكاشير، اسم واحد في كل سطر (اختياري)
          <textarea v-model="form.aliases" rows="2" />
          <small>يُستخدم الاسم الأساسي تلقائيًا في المطابقة.</small>
        </label>
        <label v-if="selected">سبب التعديل<textarea v-model.trim="form.reason" maxlength="500" rows="2" /></label>
      </div>
      <div class="modal-actions"><button type="button" :disabled="busy" @click="editor = false">رجوع</button><button class="primary" :disabled="busy">حفظ الصنف</button></div>
    </form>
  </FinanceModal>
  <FinanceModal v-if="historyRow" :title="'سجل الأسعار والتكاليف · ' + historyRow.name" :busy="historyLoading" @close="historyRow = null">
    <div class="modal-body">
      <p v-if="historyError" class="notice danger" role="alert">{{ historyError }}</p>
      <p v-if="historyLoading" role="status">جارٍ التحميل…</p>
      <section v-for="(label, field) in historyLabels" :key="field">
        <h3>{{ label }}</h3>
        <ul><li v-for="entry in history?.[field]?.data" :key="entry.effective_from">
          <bdi class="money">{{ display(entry.amount) }}</bdi> · من {{ formatDate(entry.effective_from) }} إلى {{ entry.effective_until ? formatDate(entry.effective_until) : 'الآن' }}
          <small v-if="entry.reason"> · {{ entry.reason }}</small>
        </li></ul>
        <Pagination :meta="history?.[field]" :busy="historyLoading" @page="page => loadHistory(historyRow, field, page)" />
      </section>
    </div>
  </FinanceModal>
</template>
