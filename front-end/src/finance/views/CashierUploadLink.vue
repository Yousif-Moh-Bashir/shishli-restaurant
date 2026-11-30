<script setup>
import { ref } from 'vue'
import { http, unwrap } from '../../api/http'
import { useFinanceSession } from '../session'
import { errorMessage } from '../utils'

const session = useFinanceSession()
const branch = ref(session.branches.length === 1 ? session.branches[0].uuid : '')
const url = ref(''), busy = ref(false), notice = ref(''), error = ref('')

async function change(action) {
  if (busy.value || !branch.value || !window.confirm(action === 'rotate' ? 'سيُبطل الرابط السابق لهذا الفرع. هل تريد إصدار رابط جديد؟' : 'هل تريد إلغاء رابط الرفع لهذا الفرع؟')) return
  busy.value = true
  url.value = notice.value = error.value = ''
  try {
    const result = await http.post('/finance/item-profits/cashier-link', { branch_uuid: branch.value, action }).then(unwrap)
    if (result.key) url.value = location.origin + '/item-profits/upload#key=' + result.key
    notice.value = result.key ? 'انسخ الرابط الآن وأرسله إلى الكاشير. سيظل صالحًا إلى أن تجدده أو تلغيه.' : 'تم إلغاء الرابط.'
  } catch (failure) {
    error.value = errorMessage(failure)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="page-intro"><h2>رابط رفع الكاشير</h2></div>
  <section class="card link-panel">
    <label>الفرع<select v-model="branch" :disabled="busy" @change="url = notice = error = ''">
      <option value="">اختر الفرع</option>
      <option v-for="item in session.branches" :key="item.uuid" :value="item.uuid">{{ item.name }}</option>
    </select></label>
    <div class="actions">
      <button type="button" class="primary" :disabled="busy || !branch" @click="change('rotate')">إصدار أو تجديد الرابط</button>
      <button type="button" :disabled="busy || !branch" @click="change('revoke')">إلغاء الرابط</button>
    </div>
    <p v-if="notice" class="notice success" role="status">{{ notice }}</p>
    <p v-if="error" class="notice danger" role="alert">{{ error }}</p>
    <label v-if="url">رابط الرفع<input :value="url" readonly dir="ltr" @focus="$event.target.select()"></label>
  </section>
</template>

<style scoped>
.link-panel { display: grid; padding: 1rem; gap: .85rem; max-width: 42rem; }
</style>
