<script setup>
import { computed } from 'vue'
import { useFinanceSession } from '../session'

defineProps({ period: Object })
const session = useFinanceSession()
const canView = computed(() => session.can('item_profits.view'))
const canReports = computed(() => ['view', 'reports.upload', 'reports.review', 'reports.approve', 'reports.correct']
  .some(permission => session.can(`item_profits.${permission}`)))
</script>

<template>
  <nav class="item-profit-nav" aria-label="أرباح الأصناف">
    <RouterLink v-if="canView" :to="{ path: '/item-profits', query: period }"><FinanceIcon name="chart-column" /><span>لوحة الأرباح</span></RouterLink>
    <RouterLink v-if="canReports" to="/item-profits/reports"><FinanceIcon name="history" /><span>تقارير الكاشير</span></RouterLink>
    <RouterLink v-if="canView || session.can('item_profits.catalog.manage')" to="/item-profits/items"><FinanceIcon name="boxes" /><span>الكتالوج</span></RouterLink>
    <RouterLink v-if="canView" :to="{ path: '/item-profits/analytics', query: period }"><FinanceIcon name="badge-percent" /><span>تحليل الأصناف</span></RouterLink>
  </nav>
</template>

<style>
.finance-shell .item-profit-nav { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .5rem; margin-block: .75rem 1rem; overflow: visible; }
.finance-shell .item-profit-nav > a {
  display: flex; flex-direction: row; align-items: center; justify-content: center;
  gap: .375rem; min-width: 0; min-height: 44px; padding: .5rem;
  border: 1px solid var(--line); border-radius: 9px;
  background: #fff; color: var(--primary); font-size: 13px; font-weight: 700;
}
.finance-shell .item-profit-nav > a > .icon { width: 16px; height: 16px; flex: none; }
.finance-shell .item-profit-nav > a > span {
  width: auto; color: inherit; font-size: inherit; line-height: 1.4;
  white-space: nowrap; overflow-wrap: normal; word-break: normal;
}
.finance-shell .item-profit-nav > a:hover { background: #fff8f2; border-color: var(--gold); }
.finance-shell .item-profit-nav > a.router-link-exact-active {
  background: #f8eee7; border-color: var(--gold); box-shadow: inset -2px 0 var(--gold);
}
.finance-shell .item-profit-action { display: inline-flex; justify-content: center; align-items: center; gap: .45rem; min-height: 44px; border: 1px solid var(--line); border-radius: 8px; font-size: 12px; line-height: 1.5; font-weight: 700; }
.finance-shell .item-profit-action:not(.primary) { padding: 9px 12px; background: #fff8f2; color: var(--primary); }
.finance-shell .item-profit-action:not(.primary):hover { background: #f6eded; }
@media (max-width: 1024px) {
  html:has(.item-profit-nav) { scroll-padding-top: calc(64px + env(safe-area-inset-top, 0px) + 12px); }
  .finance-shell .item-profit-nav { grid-template-columns: repeat(2, minmax(0, 1fr)); grid-auto-rows: 1fr; }
  .finance-shell .page-intro > .item-profit-action { width: 100%; }
}
</style>
