<script setup>
import { computed } from 'vue'
import { formatItemProfit as format } from '../itemProfitFormat'

const props = defineProps({
  title: String, icon: String, rows: Array, field: { type: String, default: 'profit' }, itemLink: Function,
})
const ceiling = computed(() => Math.max(0, ...props.rows.map(row => Math.abs(Number(row[props.field])))))
const width = value => ceiling.value ? Math.abs(Number(value)) / ceiling.value * 100 + '%' : '0%'
</script>

<template>
  <section class="card dashboard-sources profit-ranking">
    <div class="panel-heading"><h3>{{ title }}</h3><FinanceIcon :name="icon" /></div>
    <div v-if="!rows.length" class="empty">لا توجد نتائج لهذه الفترة.</div>
    <div v-else class="dashboard-source-list" role="list">
      <div v-for="(row, index) in rows" :key="row.uuid ?? row.category ?? ''" class="profit-rank" role="listitem">
        <component :is="itemLink ? 'RouterLink' : 'div'" :to="itemLink ? itemLink(row) : undefined"
          class="rank-row" :class="{ 'is-loss': Number(row[field]) < 0 }">
          <bdi class="rank-index">{{ format(index + 1, 'count') }}</bdi>
          <div class="dashboard-source-row rank-data">
            <div><strong>{{ row.name ?? row.category ?? 'غير مصنف' }}</strong><b><span v-if="!itemLink">الربح · </span><bdi>{{ format(row[field], field) }}</bdi></b></div>
            <div class="dashboard-trend-track" aria-hidden="true"><span :style="{ width: width(row[field]) }" /></div>
            <dl v-if="!itemLink" class="category-metrics">
              <div v-for="(label, key) in { quantity: 'الكمية', sales: 'المبيعات', cost: 'التكلفة' }" :key="key">
                <dt>{{ label }}</dt><dd><bdi>{{ format(row[key], key) }}</bdi></dd>
              </div>
            </dl>
          </div>
        </component>
      </div>
    </div>
  </section>
</template>

<style scoped>
.profit-ranking { min-width: 0; }
.profit-ranking .panel-heading > .icon { color: var(--gold); flex: none; }
.profit-ranking .empty { padding: 2rem 1rem; }
.finance-shell .profit-ranking .dashboard-source-list { grid-template-columns: minmax(0, 1fr); gap: .75rem; }
.rank-row { display: grid; grid-template-columns: 2rem minmax(0, 1fr); gap: .65rem; align-items: start; border-radius: 8px; padding: .4rem; }
a.rank-row:hover { background: #faf5f2; }
.rank-index { display: grid; place-items: center; min-height: 2rem; border-radius: 8px; color: var(--primary); background: #f4e9e4; font-weight: 700; }
.rank-data.dashboard-source-row > div:first-child { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: start; }
.rank-data strong { min-width: 0; overflow-wrap: anywhere; }
.rank-data b { margin-inline-start: auto; white-space: nowrap; font-variant-numeric: tabular-nums; }
.is-loss .rank-data b { color: #a23a3a; }
.is-loss .dashboard-trend-track > span { background: #a23a3a; }
.category-metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(6rem, 1fr)); gap: .4rem; margin: .6rem 0 0; }
.category-metrics dt { color: var(--muted); font-size: .75rem; }
.category-metrics dd { margin: 0; font-size: .82rem; font-weight: 700; }
</style>
