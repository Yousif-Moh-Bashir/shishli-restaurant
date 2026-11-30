const decimal = digits => new Intl.NumberFormat('ar-SA', { minimumFractionDigits: digits, maximumFractionDigits: digits })
const integer = decimal(0)
const summary = decimal(2)
const detail = decimal(4)
const money = new Intl.NumberFormat('ar-SA', {
  style: 'currency', currency: 'SAR', minimumFractionDigits: 2, maximumFractionDigits: 2,
})
const percent = new Intl.NumberFormat('ar-SA', {
  style: 'unit', unit: 'percent', minimumFractionDigits: 2, maximumFractionDigits: 2,
})

export function formatItemProfit(value, field, precise = false) {
  if (value == null || value === '') return '—'
  if (field === 'count' || field === 'items') return integer.format(value)
  if (field === 'quantity') return (precise ? detail : summary).format(value)
  if (['margin', 'contribution', 'percent'].includes(field)) return percent.format(value)
  return money.format(value)
}
