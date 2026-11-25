import assert from 'node:assert/strict'
import { randomInt, randomUUID } from 'node:crypto'
import { readFileSync } from 'node:fs'
import { test } from 'node:test'

const origin = 'http://127.0.0.1:8514'
const base = '/api/v1/finance/item-profits'
const branch = '11111111-1111-4111-8111-111111111111'
const other = '22222222-2222-4222-8222-222222222222'
const png = readFileSync(new URL('../../back-end/resources/images/finance/shishli-logo.png', import.meta.url))
const day = 86_400_000
const time = Date.UTC(2018, 0, 1) + randomInt(2600) * day
const date = new Date(time).toISOString().slice(0, 10)
const period = { sales_from: date, sales_to: date }

async function call(path, method = 'GET', token, body) {
  const form = body instanceof FormData
  const response = await fetch(origin + path, {
    method, headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(body && !form ? { 'Content-Type': 'application/json' } : {}) },
    body: form ? body : body ? JSON.stringify(body) : undefined,
  })
  const result = response.headers.get('content-type')?.includes('application/json') ? await response.json() : Buffer.from(await response.arrayBuffer())
  return { status: response.status, result }
}

async function login(email) {
  const response = await call('/api/v1/finance/login', 'POST', null, { email, password: 'ItemProfitPreview!26' })
  assert.equal(response.status, 200, JSON.stringify(response.result))
  return response.result.data.token
}

function expect(response, status) {
  assert.equal(response.status, status, JSON.stringify(response.result))
  return response.result.data
}

function attachment(bytes) {
  const form = new FormData()
  form.set('image', new Blob([bytes], { type: 'image/png' }), 'report.png')
  return form
}

test('private cashier report lifecycle, versioning, exact totals and concurrent approval', async () => {
  const actor = await login('catalog@example.test')
  const uploadOnly = await login('uploader@example.test')
  const reader = await login('reader@example.test')
  const run = (path, method, body, token = actor) => call(base + path, method, token, body)
  expect(await run('/reports?branch_uuid=' + other), 404)
  const draft = { branch_uuid: branch, ...period, source: 'اختبار الكاشير', external_reference: randomUUID(), creation_key: randomUUID() }
  const report = expect(await run('/reports', 'POST', draft), 201)
  const path = '/reports/' + report.uuid
  assert.equal(expect(await run('/reports', 'POST', draft), 201).uuid, report.uuid)
  expect(await run('/reports', 'POST', { ...draft, source: 'طلب مختلف' }), 409)
  expect(await run(path, 'GET', null, uploadOnly), 404)
  expect(await run(path + '/approve', 'POST', { version: 1 }), 422)
  const bytes = Buffer.concat([png, Buffer.from(randomUUID())])
  const photo = expect(await run(path + '/images', 'POST', attachment(bytes)), 201)
  assert.equal(expect(await run(path + '/images', 'POST', attachment(bytes)), 201).uuid, photo.uuid)
  const raw = await run(path + '/images/' + photo.uuid, 'GET', null, reader)
  assert.equal(raw.status, 200)
  assert.deepEqual(raw.result, bytes)
  assert.equal((await call(base + path + '/images/' + photo.uuid)).status, 401)
  expect(await run(path + '/images/' + photo.uuid, 'GET', null, uploadOnly), 404)
  expect(await run(path + '/images', 'POST', attachment(Buffer.from('fake png'))), 422)
  const otherDraft = expect(await run('/reports', 'POST', { ...draft, external_reference: randomUUID(), creation_key: randomUUID() }), 201)
  expect(await run('/reports/' + otherDraft.uuid + '/images', 'POST', attachment(bytes)), 409)
  expect(await run(path + '/images/' + photo.uuid, 'DELETE'), 200)
  expect(await run(path + '/images/' + photo.uuid), 404)
  const replacementBytes = Buffer.concat([png, Buffer.from(randomUUID())])
  const extraBytes = Buffer.concat([png, Buffer.from(randomUUID())])
  const [replacement, retry, extra] = (await Promise.all(
    [replacementBytes, replacementBytes, extraBytes].map(image => run(path + '/images', 'POST', attachment(image))),
  )).map(response => expect(response, 201))
  assert.equal(replacement.uuid, retry.uuid)
  assert.notEqual(replacement.uuid, extra.uuid)
  assert.equal(expect(await run(path), 200).images.length, 2)

  const catalog = { name: 'كيلو كباب ' + randomUUID().slice(0, 8), category: 'اختبار', aliases: [], sale_price: '12.01', production_cost: '7.02', is_active: true }
  const item = expect(await run('/items', 'POST', { ...catalog, branch_uuid: branch }), 201)
  const lines = [
    { position: 1, item_uuid: item.uuid, quantity: '1.2345', excluded: false },
    { position: 2, item_uuid: item.uuid, quantity: '2.0000', excluded: false },
    { position: 3, item_uuid: null, extracted_name: 'إجمالي كاشير', quantity: null, excluded: true },
  ]
  const estimate = expect(await run(path + '/preview', 'POST', { lines }), 200)
  assert.equal(estimate.totals.sales, '38.846345')
  assert.equal(estimate.totals.cost, '22.706190')
  assert.equal(estimate.totals.profit, '16.140155')
  assert.equal(estimate.totals.items, 1)
  expect(await run(path, 'PUT', { ...period, lines, version: 1 }, reader), 403)
  const reviewed = expect(await run(path, 'PUT', { ...period, lines, version: 1 }), 200)
  const results = await Promise.all([run(path + '/approve', 'POST', { version: reviewed.version }), run(path + '/approve', 'POST', { version: reviewed.version })])
  assert.deepEqual(results.map(item => item.status).sort(), [200, 409])
  const approved = expect(await run(path), 200)
  assert.equal(approved.status, 'approved')
  const list = expect(await run('/reports?status=approved&q=' + draft.external_reference), 200)
  assert.equal(list.data[0].approved_by, 'catalog@example.test')
  const next = new Date(time + day).toISOString().slice(0, 10)
  const nextPeriod = { sales_from: next, sales_to: next }
  const duplicate = expect(await run('/reports', 'POST', { ...draft, ...nextPeriod, creation_key: randomUUID() }), 201)
  const duplicatePath = '/reports/' + duplicate.uuid
  const duplicateSaved = expect(await run(duplicatePath, 'PUT', { ...nextPeriod, lines, version: 1 }), 200)
  expect(await run(duplicatePath + '/approve', 'POST', { version: duplicateSaved.version, overlap_reason: 'هذا الرقم مسجل سابقًا' }), 409)
  const similar = expect(await run('/reports', 'POST', { ...draft, ...nextPeriod, external_reference: randomUUID(), creation_key: randomUUID() }), 201)
  const similarPath = '/reports/' + similar.uuid
  const similarSaved = expect(await run(similarPath, 'PUT', { ...nextPeriod, lines, version: 1 }), 200)
  assert.ok(similarSaved.warnings.some(warning => warning.uuid === report.uuid))
  expect(await run(similarPath + '/approve', 'POST', { version: similarSaved.version }), 422)
  const overlapping = '/reports/' + otherDraft.uuid
  const reviewedOverlap = expect(await run(overlapping, 'PUT', { ...period, lines, version: 1 }), 200)
  expect(await run(overlapping + '/approve', 'POST', { version: reviewedOverlap.version }), 422)
  expect(await run(overlapping + '/approve', 'POST', { version: reviewedOverlap.version, overlap_reason: 'تقرير مستقل من نفس الفترة' }), 200)

  expect(await run('/items/' + item.uuid, 'PUT', { ...catalog, sale_price: '99.00', production_cost: '22.00', version: item.version }), 200)
  assert.equal(expect(await run(path), 200).totals.profit, '16.140155')
  const reason = { reason: 'تصحيح كمية مدخلة', creation_key: randomUUID(), version: approved.version }
  const correction = expect(await run(path + '/correct', 'POST', reason), 200)
  assert.equal(expect(await run(path + '/correct', 'POST', reason), 200).uuid, correction.uuid)
  assert.equal(correction.images.length, 2)
  const correctionPath = '/reports/' + correction.uuid
  expect(await run(correctionPath + '/images/' + replacement.uuid, 'DELETE'), 200)
  assert.equal(expect(await run(path), 200).images.length, 2)
  assert.equal(expect(await run(correctionPath), 200).images.length, 1)
  lines[0].quantity = '1.0000'
  const changed = expect(await run(correctionPath, 'PUT', { ...period, lines, version: correction.version }), 200)
  const corrected = expect(await run(correctionPath + '/approve', 'POST', { version: changed.version, overlap_reason: 'نسخة مصححة لتقرير سابق' }), 200)
  assert.equal(corrected.totals.profit, '14.970000')
  assert.equal(expect(await run(path), 200).status, 'replaced')
  const cancel = { version: corrected.version, reason: 'إلغاء موثق بعد المراجعة' }
  for (let attempt = 0; attempt < 2; attempt++) expect(await run(correctionPath + '/cancel', 'POST', cancel), 200)
  const stopped = expect(await run(correctionPath), 200)
  assert.equal(stopped.events.filter(event => event.action === 'cancel').length, 1)
  assert.equal(stopped.totals.profit, '14.970000')
  assert.deepEqual(expect(await run('/reports?q=' + draft.external_reference), 200).data.map(row => row.totals), [null, null, null])
  const uploadDraft = expect(await run('/reports', 'POST', { ...draft, external_reference: randomUUID(), creation_key: randomUUID() }, uploadOnly), 201)
  assert.equal(Object.hasOwn(uploadDraft, 'totals'), false)
  expect(await run('/reports/' + uploadDraft.uuid + '/preview', 'POST', { lines }, uploadOnly), 403)
})
