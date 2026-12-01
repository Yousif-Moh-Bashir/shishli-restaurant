import { normalizeAmount } from './utils.js'

const decimal = digits => new Intl.NumberFormat('ar-SA', { minimumFractionDigits: digits, maximumFractionDigits: digits })
const integer = decimal(0)
const quantity = new Intl.NumberFormat('ar-SA', { maximumFractionDigits: 4 })
const money = new Intl.NumberFormat('ar-SA', {
  style: 'currency', currency: 'SAR', minimumFractionDigits: 2, maximumFractionDigits: 2,
})
const percent = new Intl.NumberFormat('ar-SA', {
  style: 'unit', unit: 'percent', minimumFractionDigits: 2, maximumFractionDigits: 2,
})

export function quantityInputValue(value) {
  return String(value ?? '').replace(/(\.\d*?[1-9])0+$|\.0+$/, '$1')
}

export function parseQuantityInput(value) {
  const normalized = normalizeAmount(value).trim()
  if (normalized === '') return ''
  return /^\d{1,10}$/.test(normalized) && Number(normalized) > 0 ? normalized : null
}

export function formatItemProfit(value, field) {
  if (value == null || value === '') return '—'
  if (field === 'count' || field === 'items') return integer.format(value)
  if (field === 'quantity') return quantity.format(value)
  if (['margin', 'contribution', 'percent'].includes(field)) return percent.format(value)
  return money.format(value)
}
