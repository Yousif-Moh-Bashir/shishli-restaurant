<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'
const props = defineProps({ title: { type: String, default: 'تصفية النتائج' }, summary: String, collapsible: Boolean })
const media = window.matchMedia('(min-width: 1025px)')
const desktop = ref(media.matches), expanded = ref(false)
function resize() { desktop.value = media.matches; if (!media.matches) expanded.value = false }
function collapse() { if (props.collapsible || !desktop.value) expanded.value = false }
onMounted(() => media.addEventListener ? media.addEventListener('change', resize) : media.addListener(resize))
onBeforeUnmount(() => media.removeEventListener ? media.removeEventListener('change', resize) : media.removeListener(resize))
defineExpose({ collapse })
</script>
<template>
  <details class="finance-filter-panel" :class="{ 'finance-filter-panel--collapsible': collapsible }"
    :open="(!collapsible && desktop) || expanded" @toggle="(collapsible || !desktop) && (expanded = $event.target.open)">
    <summary><span><FinanceIcon name="settings" />{{ title }}</span><span class="muted finance-filter-summary">{{ summary }}</span><FinanceIcon class="finance-filter-chevron" name="chevron-down" /></summary>
    <slot />
  </details>
</template>

<style scoped>
@media (min-width: 1025px) {
.finance-filter-panel--collapsible > summary { display: flex; align-items: center; gap: .6rem; min-height: 44px; cursor: pointer; color: var(--primary); list-style: none; }
.finance-filter-panel--collapsible > summary::-webkit-details-marker { display: none; }
.finance-filter-panel--collapsible > summary > span:first-child { display: flex; align-items: center; gap: .5rem; font-weight: 700; }
.finance-filter-panel--collapsible > summary .icon { width: 17px; height: 17px; flex: none; }
.finance-filter-panel--collapsible > summary > .finance-filter-chevron { margin-inline-start: auto; }
.finance-filter-panel--collapsible[open] > summary > .finance-filter-chevron { transform: rotate(180deg); }
.finance-filter-panel--collapsible > .filters { margin-block-start: .65rem; }
}
</style>
