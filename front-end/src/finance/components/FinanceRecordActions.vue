<script setup>
import { ref } from 'vue'
import { financeApi } from '../api'
import { useFinanceSession } from '../session'
import { currency, errorMessage } from '../utils'
import FinanceModal from './FinanceModal.vue'

const props = defineProps({ kind: { type: String, required: true }, record: { type: Object, required: true } })
const emit = defineEmits(['cancelled'])
const session = useFinanceSession()
const open = ref(false), busy = ref(false), reason = ref(''), error = ref('')

function confirmCancellation() {
  reason.value = ''
  error.value = ''
  open.value = true
}

async function cancel() {
  if (busy.value || reason.value.trim().length < 5) return
  busy.value = true
  error.value = ''
  try {
    await financeApi.cancel(props.kind, props.record.uuid, props.record.version, reason.value.trim())
    open.value = false
    emit('cancelled')
  } catch (failure) {
    error.value = errorMessage(failure)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <RouterLink v-if="session.can('audit.view')" :to="{ path: '/audit', query: { subject_uuid: record.uuid } }">سجل التغييرات</RouterLink>
  <button v-if="!record.cancelled_at && session.can(kind === 'revenues' ? 'revenues.correct' : `${kind}.edit`)" type="button" @click="confirmCancellation">إلغاء العملية</button>
  <FinanceModal v-if="open" title="إلغاء العملية المالية" :busy="busy" @close="open = false">
    <form @submit.prevent="cancel">
      <div class="modal-body">
        <p>{{ record.date }} · {{ record.branch?.name }} · {{ currency(record.total ?? record.amount) }}</p>
        <p v-if="record.description">{{ record.description }}</p>
        <p class="muted">يبقى السجل محفوظًا، ويُستبعد مبلغه من الإجماليات والتقارير.</p>
        <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
        <label>سبب الإلغاء<textarea v-model="reason" required minlength="5" maxlength="2000" :disabled="busy" rows="3" /></label>
      </div>
      <div class="modal-actions">
        <button type="button" :disabled="busy" @click="open = false">رجوع</button>
        <button class="primary" :disabled="busy || reason.trim().length < 5">تأكيد الإلغاء</button>
      </div>
    </form>
  </FinanceModal>
</template>
