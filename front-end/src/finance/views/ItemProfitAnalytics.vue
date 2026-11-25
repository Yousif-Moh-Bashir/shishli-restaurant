<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { itemProfitAnalyticsApi as api } from '../itemProfitsApi'
import { useFinanceSession } from '../session'
import { errorMessage } from '../utils'
import Pagination from '../components/Pagination.vue'
import ItemProfitTrend from '../components/ItemProfitTrend.vue'

const props = defineProps({ mode: { type: String, required: true } })
const route = useRoute()
const session = useFinanceSession()
const filters = reactive({ branch_uuid: '', preset: 'all', from: '', to: '', q: '', category: '', kind: 'all', sort: 'profit', direction: 'desc',
  compare: '', compare_from: '', compare_to: '' })
const data = ref(null), applied = ref({}), busy = ref(false), exporting = ref(false), error = ref('')
const prices = ref({ page: 1, sale_price_page: 1, production_cost_page: 1 })
let request
const canExport = computed(() => session.can('item_profits.reports.export'))
const viewItem = computed(() => props.mode === 'detail')
const headings = { dashboard: 'لوحة أرباح الأصناف', list: 'تحليل الأصناف', detail: 'أداء الصنف' }
const presets = {
  all: 'جميع الفترات', today: 'اليوم', yesterday: 'الأمس', week: 'الأسبوع الحالي', last_week: 'الأسبوع السابق',
  month: 'الشهر الحالي', last_month: 'الشهر السابق', custom: 'فترة مخصصة',
}
const fields = { sales: 'المبيعات المقدّرة', cost: 'تكلفة الإنتاج', profit: 'صافي ربح الأصناف', margin: 'هامش الربح', quantity: 'الكمية المباعة', items: 'الأصناف المختلفة المباعة' }
const itemColumns = { name: 'الصنف', category: 'التصنيف', quantity: 'الكمية', sales: 'المبيعات', cost: 'تكلفة الإنتاج',
  profit: 'ربح الأصناف', margin: 'الهامش', average_profit: 'متوسط الربح', contribution: 'المساهمة' }
const rankingTitles = { best_sellers: 'الأكثر مبيعًا', best_profit: 'الأعلى ربحًا', least_profit: 'الأقل ربحًا', losses: 'الأصناف الخاسرة' }
const amountLabels = { sale_price: 'سعر البيع', production_cost: 'تكلفة الإنتاج' }
const periods = computed(() => ['today', 'week', 'month'].includes(filters.preset))
const currentScope = computed(() => {
  const { branch_uuid, preset, from, to } = applied.value
  return { branch_uuid, preset, ...(preset === 'custom' ? { from, to } : {}) }
})
const itemLink = item => ({ path: '/item-profits/analytics/' + item.uuid, query: currentScope.value })
const dateRange = ({ from, to }) => from == null ? 'جميع الفترات' : from === to ? from : `${from} – ${to}`

function display(value, key) {
  if (value == null) return '—'
  const text = String(value).replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1')
  return ['margin', 'contribution', 'percent'].includes(key) ? text + '%' : text
}

function params() {
  const { branch_uuid, preset, from, to, q, category, kind, sort, direction, compare, compare_from, compare_to } = filters
  return { branch_uuid, preset, ...(preset === 'custom' ? { from, to } : {}),
    ...(props.mode === 'list' ? { q, kind, sort, direction, ...(category === 'unclassified' ? { uncategorized: 1 }
      : category ? { category: category.slice(1) } : {}) } : {}),
    ...(props.mode === 'dashboard' ? { compare: compare === 'previous' && !periods.value ? '' : compare,
      ...(compare === 'custom' ? { compare_from, compare_to } : {}) } : {}) }
}

async function load(page = 1, historyField = null) {
  request?.abort()
  if (!filters.branch_uuid) return
  const controller = new AbortController()
  request = controller
  busy.value = true
  error.value = ''
  const query = params()
  if (viewItem.value) {
    if (historyField) prices.value[historyField + '_page'] = page
    else prices.value.page = page
    Object.assign(query, prices.value)
  } else if (props.mode === 'list') query.page = page
  try {
    const response = props.mode === 'dashboard' ? await api.dashboard(query, controller.signal)
      : viewItem.value ? await api.detail(route.params.uuid, query, controller.signal) : await api.list(query, controller.signal)
    if (!controller.signal.aborted) {
      data.value = response
      applied.value = query
    }
  } catch (failure) {
    if (!controller.signal.aborted) error.value = errorMessage(failure)
  } finally {
    if (!controller.signal.aborted) busy.value = false
  }
}

function apply() {
  prices.value = { page: 1, sale_price_page: 1, production_cost_page: 1 }
  return load()
}

function sort(key) {
  filters.direction = filters.sort === key && filters.direction === 'desc' ? 'asc' : 'desc'
  filters.sort = key
  load()
}

async function download(type) {
  if (exporting.value || !data.value) return
  exporting.value = true
  error.value = ''
  try {
    const blob = await api.csv({ ...applied.value, export: type })
    const url = URL.createObjectURL(blob)
    const link = document.createElement('a')
    link.href = url
    link.download = `item-profits-${type}.csv`
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  } catch (failure) { error.value = errorMessage(failure) }
  finally { exporting.value = false }
}

watch(() => route.fullPath, () => {
  data.value = null
  filters.branch_uuid = session.branches.find(branch => branch.uuid === route.query.branch_uuid)?.uuid ?? session.branches[0]?.uuid ?? ''
  filters.preset = Object.hasOwn(presets, route.query.preset) ? route.query.preset : 'all'
  filters.from = typeof route.query.from === 'string' ? route.query.from : ''
  filters.to = typeof route.query.to === 'string' ? route.query.to : ''
  filters.category = ''
  apply()
}, { immediate: true })
onUnmounted(() => request?.abort())
</script>

<template>
  <header class="page-intro">
    <div><h2>{{ viewItem && data ? data.item.name : headings[mode] }}</h2>
      <p>صافي ربح الأصناف هو المبيعات المقدّرة مطروحًا منها تكلفة الإنتاج. صافي الربح المحاسبي للمطعم يُحسب في التقارير المالية.</p>
    </div>
  </header>
  <nav class="analytics-nav" aria-label="أرباح الأصناف">
    <RouterLink :to="{ path: '/item-profits', query: currentScope }">لوحة الأرباح</RouterLink>
    <RouterLink :to="{ path: '/item-profits/analytics', query: currentScope }">تحليل الأصناف</RouterLink>
    <RouterLink to="/item-profits/reports">تقارير الكاشير</RouterLink>
    <RouterLink to="/item-profits/items">الكتالوج</RouterLink>
  </nav>
  <form v-if="filters.branch_uuid" class="card filters" @submit.prevent="apply">
    <label>الفرع <select v-model="filters.branch_uuid" :disabled="viewItem"><option v-for="branch in session.branches" :key="branch.uuid" :value="branch.uuid">{{ branch.name }}</option></select></label>
    <label>فترة المبيعات <select v-model="filters.preset"><option v-for="(label, key) in presets" :key="key" :value="key">{{ label }}</option></select></label>
    <template v-if="filters.preset === 'custom'">
      <label>من <input v-model="filters.from" type="date" required></label>
      <label>إلى <input v-model="filters.to" type="date" :min="filters.from" required></label>
    </template>
    <template v-if="mode === 'dashboard'">
      <label>المقارنة <select v-model="filters.compare"><option value="">بدون مقارنة</option><option v-if="periods" value="previous">الفترة السابقة المماثلة</option><option value="custom">فترة مقارنة مخصصة</option></select></label>
      <template v-if="filters.compare === 'custom'">
        <label>بداية فترة المقارنة <input v-model="filters.compare_from" type="date" required></label>
        <label>نهاية فترة المقارنة <input v-model="filters.compare_to" type="date" :min="filters.compare_from" required></label>
      </template>
    </template>
    <template v-if="mode === 'list'">
      <label>بحث عن صنف <input v-model.trim="filters.q" maxlength="160" type="search"></label>
      <label>التصنيف <select v-model="filters.category"><option value="">جميع التصنيفات</option><option value="unclassified">غير مصنف</option><option v-for="category in data?.categories.filter(Boolean)" :key="category" :value="'c' + category">{{ category }}</option></select></label>
      <label>حالة المبيعات <select v-model="filters.kind"><option value="all">كل الأصناف</option><option value="sold">مباعة</option><option value="unsold">بلا مبيعات</option><option value="loss">خاسرة</option></select></label>
    </template>
    <button class="primary" :disabled="busy">تطبيق الفلاتر</button>
  </form>
  <p v-else class="notice">لا يوجد فرع متاح لهذا الحساب.</p>
  <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
  <p v-if="busy" role="status" class="muted">جارٍ تحميل التحليل…</p>
  <template v-if="data">
    <div class="analytics-context">
      <p><bdi>{{ dateRange(data.period) }}</bdi> · توقيت السعودية. يبدأ الأسبوع يوم الأحد.</p>
      <button v-if="canExport && !viewItem" type="button" :disabled="exporting || busy" @click="download(mode === 'list' ? 'items' : 'reports')">تصدير CSV {{ mode === 'list' ? 'للتحليل' : 'للتقارير المعتمدة' }}</button>
    </div>
    <p class="notice">يُحتسب التقرير الممتد مرة واحدة إذا كانت فترة مبيعاته كاملة داخل الفلتر. يظهر على المخطط بنطاقه الفعلي. لذلك قد تختلف نتيجة فترة كاملة عن مجموع أيامها.
      <template v-if="data.partial"> تقارير معتمدة متداخلة مع الفلتر استُبعدت: {{ data.partial }}.</template>
      <template v-if="data.multi_day"> تقارير ممتدة مشمولة: {{ data.multi_day }}.</template>
    </p>
    <div v-if="mode !== 'list'" class="stats-grid">
      <article v-for="(title, key) in fields" v-show="key !== 'items' || mode === 'dashboard'" :key="key" class="card stat">
        <div>{{ title }}</div><strong><bdi>{{ display(data.totals[key], key) }}</bdi></strong>
      </article>
      <template v-if="mode === 'dashboard'">
        <article class="card stat"><div>التقارير المعتمدة</div><strong>{{ data.approved }}</strong></article>
        <article class="card stat"><div>التقارير غير المكتملة</div><strong>{{ data.incomplete }}</strong><small>مسودات تنتظر الاعتماد</small></article>
      </template>
    </div>
    <ItemProfitTrend v-if="data.trend" :entries="data.trend" />
    <template v-if="mode === 'dashboard'">
      <section v-if="data.comparison" class="card analytics-section">
        <h3>مقارنة مع <bdi>{{ dateRange(data.comparison.period) }}</bdi></h3>
        <div class="table-wrap"><table><thead><tr><th>المؤشر</th><th>الحالية</th><th>السابقة</th><th>التغير</th><th>نسبة التغير</th></tr></thead>
          <tbody><tr v-for="(row, key) in data.comparison.metrics" :key="key"><th>{{ fields[key] }}</th>
            <td><bdi>{{ display(data.totals[key]) }}</bdi></td><td><bdi>{{ display(row.previous) }}</bdi></td>
            <td><bdi>{{ display(row.change) }}</bdi></td><td><bdi>{{ display(row.percent, 'percent') }}</bdi></td>
          </tr></tbody></table></div>
        <small>تعرض النسبة عند وجود أساس غير صفري، وتُقاس إلى القيمة المطلقة للفترة السابقة.</small>
      </section>
      <div class="rankings">
        <section v-for="(rows, key) in data.rankings" :key="key" class="card analytics-section">
          <h3>{{ rankingTitles[key] }}</h3>
          <p v-if="!rows.length" class="muted">لا توجد أصناف لهذه القائمة.</p>
          <ol v-else><li v-for="item in rows" :key="item.uuid"><RouterLink :to="itemLink(item)">{{ item.name }}</RouterLink>
            <bdi>{{ display(key === 'best_sellers' ? item.quantity : item.profit) }}</bdi></li></ol>
        </section>
      </div>
      <section class="card analytics-section">
        <h3>تحليل تصنيفات التقارير المعتمدة</h3>
        <div class="table-wrap"><table><thead><tr><th>التصنيف</th><th>الكمية</th><th>المبيعات</th><th>التكلفة</th><th>الأرباح</th></tr></thead>
          <tbody><tr v-for="row in data.categories" :key="row.category ?? ''"><th>{{ row.category ?? 'غير مصنف' }}</th>
            <td v-for="key in ['quantity','sales','cost','profit']" :key="key"><bdi>{{ display(row[key]) }}</bdi></td></tr></tbody>
        </table></div>
        <p v-if="!data.categories.length" class="muted">لا توجد مبيعات معتمدة للفترة المختارة.</p>
      </section>
    </template>
    <template v-if="mode === 'list'">
      <section class="card analytics-section">
        <div class="table-wrap"><table aria-label="تحليل الأصناف">
          <thead><tr><th v-for="(title, key) in itemColumns" :key="key" :aria-sort="applied.sort === key ? (applied.direction === 'asc' ? 'ascending' : 'descending') : undefined">
            <button type="button" :disabled="busy" @click="sort(key)">{{ title }}</button>
          </th></tr></thead>
          <tbody><tr v-for="row in data.rows.data" :key="row.uuid">
            <td><RouterLink :to="itemLink(row)">{{ row.name }}</RouterLink></td><td>{{ row.category ?? 'غير مصنف' }}</td>
            <td v-for="key in ['quantity','sales','cost','profit','margin','average_profit','contribution']" :key="key"><bdi>{{ display(row[key], key) }}</bdi></td>
          </tr></tbody>
        </table></div>
        <p v-if="!data.rows.data.length" class="muted">لا توجد أصناف تطابق الفلاتر.</p>
        <small>المساهمة تُنسب إلى إجمالي ربح الفرع للفترة عند كونه موجبًا. عمود التصنيف هنا يعرض تصنيف الكتالوج الحالي.</small>
        <Pagination :meta="data.rows" @page="load" />
      </section>
    </template>
    <template v-if="viewItem">
      <div class="rankings">
        <section v-for="(label, key) in amountLabels" :key="key" class="card analytics-section">
          <h3>{{ label }}</h3>
          <p>القيمة الحالية <bdi>{{ display(data.current[key]) }}</bdi></p>
          <p>المتوسط التاريخي المرجّح بالكميات <bdi>{{ display(key === 'sale_price' ? data.historical_sale_price : data.historical_production_cost) }}</bdi></p>
          <h4>سجل التغييرات</h4>
          <ul><li v-for="entry in data.history[key].data" :key="entry.effective_from"><bdi>{{ entry.effective_from }} UTC · {{ display(entry.amount) }}</bdi>
            <span v-if="entry.reason"> · {{ entry.reason }}</span></li></ul>
          <Pagination :meta="data.history[key]" @page="page => load(page, key)" />
        </section>
      </div>
      <section class="card analytics-section">
        <h3>التقارير التي ظهر فيها الصنف</h3>
        <div class="table-wrap"><table><thead><tr><th>التقرير</th><th>فترة المبيعات</th><th>الكمية</th><th>المبيعات</th><th>التكلفة</th><th>الربح</th></tr></thead>
          <tbody><tr v-for="row in data.reports.data" :key="row.uuid"><td><RouterLink :to="'/item-profits/reports/' + row.uuid">{{ row.reference }}</RouterLink></td>
            <td><bdi>{{ dateRange(row) }}</bdi></td><td v-for="key in ['quantity','sales','cost','profit']" :key="key"><bdi>{{ display(row[key]) }}</bdi></td>
          </tr></tbody></table></div>
        <p v-if="!data.reports.data.length" class="muted">لا توجد تقارير معتمدة لهذا الصنف في الفترة.</p>
        <Pagination :meta="data.reports" @page="load" />
      </section>
    </template>
  </template>
</template>

<style scoped>
.analytics-nav, .analytics-context { display: flex; flex-wrap: wrap; gap: .5rem 1rem; align-items: center; margin-block: 1rem; }
.analytics-nav a { color: var(--primary); background: #f4eae4; }
.analytics-context { justify-content: space-between; }
.analytics-section { margin-block: .75rem; padding: 1rem; min-width: 0; }
.analytics-section a { color: var(--primary); text-decoration: underline; }
.rankings { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; }
.rankings ol { padding-inline-start: 1.4rem; }
.rankings li { padding: .3rem; overflow-wrap: anywhere; }
.rankings ol bdi { margin-inline-start: .65rem; font-weight: 700; }
@media (max-width: 650px) { .rankings { grid-template-columns: minmax(0, 1fr); } }
</style>
