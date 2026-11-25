import assert from 'node:assert/strict'
import { test } from 'node:test'
import { matchItem } from '../src/finance/ocr/matching.js'
import { pairRows, readQuantity } from '../src/finance/ocr/rows.js'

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

test('pairing keeps duplicate names separate and does not shift rows after a missing cell', () => {
  const cells = values => values.map(([text, y]) => ({ text, y, confidence: 99 }))
  const rows = pairRows(cells([['بطاطس صغير', 10], ['بطاطس صغير', 52], ['مشكل', 94]]),
    cells([['7.00', 12], ['2.25', 95], ['4.00', 132]]))
  assert.deepEqual(rows.map(({ name, quantity }) => [name, quantity]), [
    ['بطاطس صغير', '7.00'], ['بطاطس صغير', null], ['مشكل', '2.25'], ['', '4.00'],
  ])
  assert.equal(rows[1].uncertain, true)
})
