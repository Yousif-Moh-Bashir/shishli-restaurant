<script setup>
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { itemProfitAnalyticsApi as api } from '../itemProfitsApi'
import { useFinanceSession } from '../session'
import { errorMessage } from '../utils'
import Pagination from '../components/Pagination.vue'
import ItemProfitTrend from '../components/ItemProfitTrend.vue'
import ItemProfitRanking from '../components/ItemProfitRanking.vue'
import { formatItemProfit as display } from '../itemProfitFormat'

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
const rankingIcons = { best_sellers: 'chart-column', best_profit: 'wallet', least_profit: 'history', losses: 'wallet' }
const statIcons = { sales: 'wallet', cost: 'tags', profit: 'chart-column', margin: 'badge-percent', quantity: 'store', items: 'boxes' }
const amountLabels = { sale_price: 'سعر البيع', production_cost: 'تكلفة الإنتاج' }
const periods = computed(() => ['today', 'week', 'month'].includes(filters.preset))
const currentScope = computed(() => {
  const { branch_uuid, preset, from, to } = applied.value
  return { branch_uuid, preset, ...(preset === 'custom' ? { from, to } : {}) }
})
const itemLink = item => ({ path: '/item-profits/analytics/' + item.uuid, query: currentScope.value })
const dateRange = ({ from, to }) => from == null ? 'جميع الفترات' : from === to ? from : `${from} – ${to}`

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
  <p v-if="busy" role="status" class="loading card">جارٍ تحميل التحليل…</p>
  <template v-if="data">
    <div class="analytics-context">
      <p><bdi>{{ dateRange(data.period) }}</bdi> · توقيت السعودية. يبدأ الأسبوع يوم الأحد.</p>
      <button v-if="canExport && !viewItem" type="button" :disabled="exporting || busy" @click="download(mode === 'list' ? 'items' : 'reports')">تصدير CSV {{ mode === 'list' ? 'للتحليل' : 'للتقارير المعتمدة' }}</button>
    </div>
    <p class="notice">يُحتسب التقرير الممتد مرة واحدة إذا كانت فترة مبيعاته كاملة داخل الفلتر. يظهر على المخطط بنطاقه الفعلي. لذلك قد تختلف نتيجة فترة كاملة عن مجموع أيامها.
      <template v-if="data.partial"> تقارير معتمدة متداخلة مع الفلتر استُبعدت <bdi>{{ display(data.partial, 'count') }}</bdi>.</template>
      <template v-if="data.multi_day"> تقارير ممتدة مشمولة <bdi>{{ display(data.multi_day, 'count') }}</bdi>.</template>
    </p>
    <section v-if="mode !== 'list'" class="card dashboard-period-card profit-overview" aria-label="مؤشرات الفترة">
      <div class="dashboard-period-heading"><h3>ملخص أرباح الأصناف</h3><FinanceIcon name="chart-column" /></div>
      <div class="stats-grid profit-stats">
        <article v-for="(title, key) in fields" v-show="key !== 'items' || mode === 'dashboard'" :key="key" class="card stat">
          <div><span>{{ title }}</span><span class="stat-symbol"><FinanceIcon :name="statIcons[key]" /></span></div>
          <strong :class="{ negative: Number(data.totals[key]) < 0 }"><bdi>{{ display(data.totals[key], key, viewItem) }}</bdi></strong>
        </article>
        <template v-if="mode === 'dashboard'">
          <article class="card stat"><div><span>التقارير المعتمدة</span><span class="stat-symbol"><FinanceIcon name="badge-check" /></span></div><strong><bdi>{{ display(data.approved, 'count') }}</bdi></strong></article>
          <article class="card stat"><div><span>التقارير غير المكتملة</span><span class="stat-symbol"><FinanceIcon name="history" /></span></div><strong><bdi>{{ display(data.incomplete, 'count') }}</bdi></strong></article>
        </template>
      </div>
    </section>
    <ItemProfitTrend v-if="data.trend" :entries="data.trend" />
    <template v-if="mode === 'dashboard'">
      <section v-if="data.comparison" class="card analytics-section">
        <div class="dashboard-period-heading"><h3>مقارنة مع <bdi>{{ dateRange(data.comparison.period) }}</bdi></h3><FinanceIcon name="history" /></div>
        <div class="table-wrap finance-responsive-wrap"><table class="finance-responsive-table"><thead><tr><th>المؤشر</th><th>الحالية</th><th>السابقة</th><th>التغير</th><th>نسبة التغير</th></tr></thead>
          <tbody><tr v-for="(row, key) in data.comparison.metrics" :key="key"><th>{{ fields[key] }}</th>
            <td><span class="finance-cell-label">الحالية</span><bdi class="finance-cell-value">{{ display(data.totals[key], key) }}</bdi></td>
            <td><span class="finance-cell-label">السابقة</span><bdi class="finance-cell-value">{{ display(row.previous, key) }}</bdi></td>
            <td :class="{ negative: Number(row.change) < 0 }"><span class="finance-cell-label">التغير</span><bdi class="finance-cell-value">{{ display(row.change, key) }}</bdi></td>
            <td><span class="finance-cell-label">نسبة التغير</span><bdi class="finance-cell-value">{{ display(row.percent, 'percent') }}</bdi></td>
          </tr></tbody></table></div>
        <small>تعرض النسبة عند وجود أساس غير صفري، وتُقاس إلى القيمة المطلقة للفترة السابقة.</small>
      </section>
      <div class="rankings">
        <ItemProfitRanking v-for="(rows, key) in data.rankings" :key="key" :title="rankingTitles[key]"
          :icon="rankingIcons[key]" :field="key === 'best_sellers' ? 'quantity' : 'profit'" :rows="rows" :item-link="itemLink" />
      </div>
      <ItemProfitRanking class="category-ranking" title="تحليل تصنيفات التقارير المعتمدة" icon="tags" :rows="data.categories" />
    </template>
    <template v-if="mode === 'list'">
      <section class="card analytics-section">
        <div class="table-wrap finance-responsive-wrap"><table class="finance-responsive-table" aria-label="تحليل الأصناف">
          <thead><tr><th v-for="(title, key) in itemColumns" :key="key" :aria-sort="applied.sort === key ? (applied.direction === 'asc' ? 'ascending' : 'descending') : undefined">
            <button type="button" :disabled="busy" @click="sort(key)">{{ title }}</button>
          </th></tr></thead>
          <tbody><tr v-for="row in data.rows.data" :key="row.uuid">
            <td><span class="finance-cell-label">الصنف</span><RouterLink class="finance-cell-value" :to="itemLink(row)">{{ row.name }}</RouterLink></td>
            <td><span class="finance-cell-label">التصنيف</span><span class="finance-cell-value">{{ row.category ?? 'غير مصنف' }}</span></td>
            <td v-for="key in ['quantity','sales','cost','profit','margin','average_profit','contribution']" :key="key"
              :class="{ negative: Number(row[key]) < 0 }"><span class="finance-cell-label">{{ itemColumns[key] }}</span><bdi class="finance-cell-value">{{ display(row[key], key, true) }}</bdi></td>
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
            <td><bdi>{{ dateRange(row) }}</bdi></td><td v-for="key in ['quantity','sales','cost','profit']" :key="key"
              :class="{ negative: Number(row[key]) < 0 }"><bdi>{{ display(row[key], key, true) }}</bdi></td>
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
.category-ranking { margin-block-start: .75rem; }
.profit-overview { padding: clamp(.8rem, 2vw, 1.4rem); }
.profit-stats { margin: 0; grid-auto-rows: 1fr; }
.profit-stats .stat { display: flex; flex-direction: column; min-width: 0; }
.profit-stats .stat > div { align-items: flex-start; gap: .4rem; min-height: 2rem; }
.profit-stats .stat-symbol { flex: none; }
.profit-stats .stat strong { margin-block-start: auto; padding-block-start: .55rem; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.profit-stats strong.negative { color: #a23a3a; }
@media (max-width: 650px) {
  .rankings { grid-template-columns: minmax(0, 1fr); }
  .profit-stats .stat { padding: .625rem; }
  .profit-stats .stat-symbol { width: 1.5rem; height: 1.5rem; }
  .profit-stats strong { font-size: 1rem; }
}
@media (max-width: 1024px) {
  .finance-responsive-table[aria-label="تحليل الأصناف"] thead {
    position: static; display: block; width: auto; height: auto; clip-path: none; white-space: normal; margin-block-end: .75rem;
  }
  .finance-responsive-table[aria-label="تحليل الأصناف"] thead tr { display: flex; gap: .25rem; flex-wrap: wrap; padding: 0; border: 0; }
  .finance-responsive-table[aria-label="تحليل الأصناف"] thead th { background: none; padding: 0; }
  .finance-responsive-table[aria-label="تحليل الأصناف"] thead button { padding-inline: .45rem; font-size: .75rem; }
}
</style>
