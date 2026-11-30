<script setup>
import { computed, ref, watch, onBeforeUnmount } from 'vue'

const props = defineProps({ modelValue: { default: null }, busy: Boolean, hasStoredAttachment: Boolean, reportImages: Boolean })
const emit = defineEmits(['update:modelValue'])
const fileInput = ref(null), cameraInput = ref(null), previews = ref([]), error = ref('')
const files = computed(() => props.reportImages ? props.modelValue ?? [] : props.modelValue ? [props.modelValue] : [])
const imageTypes = 'image/jpeg,image/png,image/webp'
function releasePreview() {
  for (const { url } of previews.value) if (url) URL.revokeObjectURL(url)
  previews.value = []
}
watch(files, selected => {
  releasePreview()
  previews.value = selected.map(file => ({ file, url: props.reportImages || /\.(jpe?g|png)$/i.test(file.name) ? URL.createObjectURL(file) : '' }))
}, { immediate: true })
onBeforeUnmount(releasePreview)
function choose(event) {
  const selected = Array.from(event.target.files ?? [])
  event.target.value = ''
  if (!selected.length || props.busy) return
  error.value = ''
  if (props.reportImages) {
    const accepted = selected.filter(file => {
      if (file.type ? !imageTypes.split(',').includes(file.type) : !/\.(jpe?g|png|webp)$/i.test(file.name)) {
        error.value = 'اختر صورة JPG أو PNG أو WebP.'
        return false
      }
      if (file.size > 8 * 1024 * 1024) {
        error.value = 'حجم الصورة يجب ألا يتجاوز 8 ميغابايت.'
        return false
      }
      return true
    })
    if (accepted.length) emit('update:modelValue', [...files.value, ...accepted])
    return
  }
  const [file] = selected
  if (!/\.(pdf|jpe?g|png)$/i.test(file.name) || (file.type && !['application/pdf', 'image/jpeg', 'image/png'].includes(file.type))) {
    error.value = 'اختر صورة JPG أو PNG، أو مستند PDF.'
    return
  }
  if (file.size > 10 * 1024 * 1024) { error.value = 'حجم المرفق يجب ألا يتجاوز 10 ميغابايت.'; return }
  emit('update:modelValue', file)
}
function clear(index) {
  if (props.busy) return
  error.value = ''
  emit('update:modelValue', props.reportImages ? files.value.filter((_, position) => position !== index) : null)
}
</script>
<template>
  <section class="finance-attachment" :aria-label="reportImages ? 'صور تقرير الكاشير' : 'مرفق فاتورة المشتريات'">
    <div class="finance-attachment-heading"><strong>{{ reportImages ? 'صور تقرير الكاشير' : 'صورة الفاتورة أو المستند' }}</strong><span class="muted">اختياري</span></div>
    <p class="muted">{{ reportImages ? 'اختر صور التقرير من جهازك أو التقط صورة واضحة لكل صفحة.' : 'اختر صورة من جهازك أو التقط صورة واضحة للفاتورة.' }}</p>
    <input ref="fileInput" class="finance-attachment-input" type="file" :accept="reportImages ? imageTypes : '.pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png'"
      :multiple="reportImages" :disabled="busy" :aria-label="reportImages ? 'اختيار صور التقرير' : 'اختيار ملف الفاتورة'" @change="choose">
    <input ref="cameraInput" class="finance-attachment-input finance-camera-input" type="file" :accept="reportImages ? imageTypes : 'image/jpeg,image/png'"
      capture="environment" :disabled="busy" :aria-label="reportImages ? 'التقاط صورة التقرير' : 'التقاط صورة الفاتورة'" @change="choose">
    <div class="finance-attachment-actions">
      <button type="button" :disabled="busy" @click="fileInput.click()"><FinanceIcon name="upload" />{{ reportImages ? 'اختيار صور من المعرض' : modelValue ? 'تغيير الملف' : 'اختيار صورة أو PDF' }}</button>
      <button type="button" :disabled="busy" @click="cameraInput.click()"><FinanceIcon name="panels-top-left" />التقاط صورة</button>
    </div>
    <div v-for="({ file, url }, index) in previews" :key="url || file.name" class="finance-attachment-selected">
      <img v-if="url" :src="url" :alt="reportImages ? 'معاينة صفحة التقرير' : 'معاينة صورة الفاتورة المختارة'">
      <div v-else class="finance-attachment-pdf"><strong>PDF</strong><span>مستند الفاتورة المختار</span></div>
      <div class="finance-attachment-file"><div><strong>{{ file.name }}</strong><small>{{ Math.ceil(file.size / 1024).toLocaleString('ar-SA') }} كيلوبايت · لم يُحفظ بعد</small></div><button type="button" :disabled="busy" @click="clear(index)" aria-label="إزالة الملف المختار"><FinanceIcon name="x" />إزالة الاختيار</button></div>
    </div>
    <p v-if="error" class="notice danger" role="alert">{{ error }}<span v-if="!reportImages && modelValue"> بقي الملف المختار سابقًا دون تغيير.</span></p>
    <small>{{ reportImages ? 'JPG أو PNG أو WebP · حتى 8 ميغابايت للصورة.' : 'JPG أو PNG أو PDF · حتى 10 ميغابايت.' }} خيار الكاميرا يعتمد على دعم جهازك ومتصفحك.</small>
    <small v-if="hasStoredAttachment">يوجد مرفق محفوظ. الملف الجديد يستبدله عند الحفظ؛ إزالة الاختيار لا تحذف المرفق المحفوظ.</small>
  </section>
</template>
