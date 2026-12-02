import assert from 'node:assert/strict'
import { test } from 'node:test'
import { matchItem } from '../src/finance/ocr/matching.js'
import { hasFixedDecimals, pairRows, readQuantity, verifyQuantity } from '../src/finance/ocr/rows.js'
import { formatItemProfit, parseQuantityInput, quantityInputValue } from '../src/finance/itemProfitFormat.js'

test('quantity display trims padding while manual edits reject non-integers', () => {
  assert.equal(quantityInputValue('1.0000'), '1')
  assert.equal(quantityInputValue('1.0250'), '1.025')
  assert.equal(quantityInputValue('1.0001'), '1.0001')
  assert.equal(formatItemProfit('1.0000', 'quantity'), new Intl.NumberFormat('ar-SA').format(1))
  assert.equal(formatItemProfit('1.0001', 'quantity'), new Intl.NumberFormat('ar-SA', { maximumFractionDigits: 4 }).format(1.0001))
  assert.equal(parseQuantityInput('١٢'), '12')
  assert.equal(parseQuantityInput(''), '')
  for (const invalid of ['0', '-2', '1.0000', '١٫٥', '1e2', '12345678901']) {
    assert.equal(parseQuantityInput(invalid), null)
  }
})

test('catalog exact names precede aliases and safe normalization; size and meat are not guessed', () => {
  const chicken = { name: 'كباب دجاج', aliases: ['كباب فراخ'] }
  const lamb = { name: 'كباب لحم', aliases: [] }
  const half = { name: 'نص دجاج تركي', aliases: [] }
  const items = [chicken, lamb, half]
  assert.equal(matchItem('كباب دجاج', items).item, chicken)
  assert.equal(matchItem('كباب فراخ', items).item, chicken)
  assert.equal(matchItem('كَبـاب لحم', items).item, lamb)
  assert.equal(matchItem('دجاج تركي', items).item, null)
  assert.equal(matchItem('نفر كباب لحم', items).item, null)
  assert.ok(matchItem('نفر كباب لحم', items).suggestions.includes(lamb))
  assert.equal(matchItem('كباب لحم', [...items, { name: 'كباب لحم', aliases: [] }]).item, null)
})

test('quantity validation preserves decimals and rejects incomplete or ambiguous OCR', () => {
  assert.equal(readQuantity('١٢٫٥٠'), '12.50')
  assert.equal(readQuantity('۳.۲'), '3.2')
  for (const invalid of ['', 'رسالة', '4..5', '1 00', '0', '4.']) assert.equal(readQuantity(invalid), null)
})

test('decimal recovery requires a second reading and preserves genuine large quantities', () => {
  const read = (text, confidence = 93) => ({ text, confidence })
  assert.equal(hasFixedDecimals(['1.00', '7.00', '14.00', '200'].map(value => read(value))), true)
  assert.equal(verifyQuantity(read('200'), [read('2.00')], true).text, '2.00')
  assert.equal(verifyQuantity(read('200'), [read('2.00', 42)], true).text, '200')
  assert.equal(verifyQuantity(read('200'), [], true).needsReview, true)
  assert.equal(verifyQuantity(read('200'), [read('200')], false).needsReview, false)
  assert.equal(verifyQuantity(read('1234.00'), [], true).text, '1234.00')
})

test('suggestions rank OCR typos without confirming different cuts or weights', () => {
  const chicken = { name: 'سندوتش كباب دجاج', aliases: [] }
  const lamb = { name: 'سندوتش كباب لحم', aliases: [] }
  const kilo = { name: 'كيلو كباب لحم', aliases: [] }
  const portion = { name: 'نفر كباب لحم', aliases: [] }
  const items = [lamb, kilo, portion, chicken]
  const result = matchItem('سندوش كباب دحاج', items)
  assert.equal(result.item, null)
  assert.equal(result.suggestions[0], chicken)
  assert.ok(result.suggestions.length <= 3)
  assert.equal(matchItem('نفر كباب نحم', items).suggestions[0], portion)
})

test('pairing keeps duplicate names separate and does not shift rows after a missing cell', () => {
  const cells = values => values.map(([text, y]) => ({ text, y, confidence: 99 }))
  const rows = pairRows(cells([['بطاطس صغير', 10], ['بطاطس صغير', 52], ['مشكل', 94]]),
    cells([['7.00', 12], ['2.25', 95], ['4.00', 132]]))
  assert.deepEqual(rows.map(({ name, quantity }) => [name, quantity]), [
    ['بطاطس صغير', '7.00'], ['بطاطس صغير', null], ['مشكل', '2.25'], ['', '4.00'],
  ])
  assert.equal(rows[1].uncertain, true)
})
