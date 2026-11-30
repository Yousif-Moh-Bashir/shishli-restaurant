<script setup>
import { computed } from 'vue'
import { formatItemProfit as display } from '../itemProfitFormat'

const props = defineProps({ entries: Array })
const series = [
  { key: 'sales', label: 'المبيعات' },
  { key: 'cost', label: 'تكلفة الإنتاج' },
  { key: 'profit', label: 'ربح الأصناف' },
]
const scale = computed(() => (props.entries ?? []).reduce((max, row) =>
  Math.max(max, ...series.map(({ key }) => Math.abs(Number(row[key])))), 1))
</script>

<template>
  <section class="card trend">
    <h3>المبيعات والتكاليف والأرباح عبر الزمن</h3>
    <p v-if="!entries?.length" class="muted">لا توجد تقارير معتمدة لهذه الفترة.</p>
    <template v-else>
      <ul class="key">
        <li v-for="field in series" :key="field.key"><i :class="field.key" />{{ field.label }}</li>
      </ul>
      <div class="plot" tabindex="0" aria-label="مخطط نطاقات المبيعات">
        <div v-for="row in entries" :key="row.from + row.to" class="bucket">
          <div class="bars">
            <div v-for="field in series" :key="field.key" class="track">
              <div :class="[field.key, { negative: Number(row[field.key]) < 0 }]"
                :style="{ height: Math.abs(Number(row[field.key])) / scale * 48 + '%' }"
                :title="`${field.label} · ${display(row[field.key])}`" />
            </div>
          </div>
          <span>{{ row.from }}<template v-if="row.from !== row.to"><br>{{ row.to }}</template></span>
        </div>
      </div>
      <details>
        <summary>قيم المخطط</summary>
        <div class="table-wrap"><table><thead><tr><th>فترة المبيعات</th><th v-for="field in series" :key="field.key">{{ field.label }}</th></tr></thead>
          <tbody><tr v-for="row in entries" :key="row.from + row.to"><td>{{ row.from }}<span v-if="row.from !== row.to"> – {{ row.to }}</span></td>
            <td v-for="field in series" :key="field.key" :class="{ negative: Number(row[field.key]) < 0 }"><bdi>{{ display(row[field.key]) }}</bdi></td>
          </tr></tbody>
        </table></div>
      </details>
    </template>
  </section>
</template>

<style scoped>
.trend { padding: 1rem; min-width: 0; margin-block: 1rem; }
.trend details { max-width: 100%; }
.key { display: flex; flex-wrap: wrap; gap: .8rem; list-style: none; padding: 0; font-size: .82rem; }
.key i { display: inline-block; width: .7rem; height: .7rem; margin-inline-end: .35rem; border-radius: 2px; }
.plot { display: flex; direction: ltr; gap: .85rem; overflow-x: auto; padding: .35rem .25rem; }
.bucket { min-width: 6rem; text-align: center; font-size: .72rem; }
.bars { direction: rtl; display: flex; justify-content: center; height: 9rem; border-block: 1px solid #ece4de; }
.track { width: 1.15rem; position: relative; background: linear-gradient(transparent 49.5%, #cdbcb3 49.5%, #cdbcb3 50.5%, transparent 50.5%); }
.track > div { position: absolute; bottom: 50%; width: .88rem; border-radius: 2px; }
.track .negative { top: 50%; bottom: auto; }
.sales { background: var(--primary); }
.cost { background: var(--gold); }
.profit { background: var(--green); }
.track .negative { background: #a23a3a; }
</style>
