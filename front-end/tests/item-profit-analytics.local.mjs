import assert from 'node:assert/strict'
import { randomInt, randomUUID } from 'node:crypto'
import { writeFileSync } from 'node:fs'
import { test } from 'node:test'

const origin = 'http://127.0.0.1:8514'
const scope = '/finance/item-profits'
const branch = '11111111-1111-4111-8111-111111111111'
const forbiddenBranch = '22222222-2222-4222-8222-222222222222'

async function call(path, { method = 'GET', token, body, status = 200 } = {}) {
  const response = await fetch(origin + '/api/v1' + path, {
    method, headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...(body ? { 'Content-Type': 'application/json' } : {}) },
    body: body ? JSON.stringify(body) : undefined,
  })
  const content = Buffer.from(await response.arrayBuffer())
  assert.equal(response.status, status, `${method} ${path} ${content.toString()}`)
  return response.headers.get('content-type')?.includes('json') ? JSON.parse(content).data : content
}

async function login(email) {
  return (await call('/finance/login', { method: 'POST', body: { email, password: 'ItemProfitPreview!26' } })).token
}

test('analytics uses signed, quantity-weighted approved snapshots and enforces CSV access', async () => {
  const [token, reader, uploader] = await Promise.all(['catalog', 'reader', 'uploader'].map(name => login(name + '@example.test')))
  const run = (path, options) => call(scope + path, { token, ...options })
  const stamp = randomUUID().slice(0, 8)
  const epoch = Date.UTC(2000, 0, 1) + randomInt(1000) * 5 * 86400000
  const date = add => new Date(epoch + add * 86400000).toISOString().slice(0, 10)
  const salesPeriod = (start, end = start) => ({ sales_from: date(start), sales_to: date(end) })
  const query = (from, to, extra = {}) => '?' + new URLSearchParams({
    branch_uuid: branch, preset: 'custom', from: date(from), to: date(to), ...extra,
  })
  const branch_uuid = branch
  const categories = await run('/categories?' + new URLSearchParams({ branch_uuid }))
  const itemBody = { aliases: [], is_active: true, category: categories.restaurant[0] ?? null }
  const item = (name, sale_price, production_cost, category = itemBody.category) => run('/items', {
    method: 'POST', status: 201, body: { ...itemBody, category, name, branch_uuid: branch, sale_price, production_cost },
  })
  const profitable = await item('=صنف الاختبار ' + stamp, '12.01', '7.02')
  const negative = await item('طبق خاسر ' + stamp, '0.00', '3.00', null)
  const unsold = await item('صنف بلا مبيعات ' + stamp, '10.00', '2.00')
  await run('/items', { method: 'POST', status: 422, body: { ...itemBody, branch_uuid, name: 'صنف ' + stamp,
    category: 'تصنيف غير موجود ' + stamp, sale_price: '10.00', production_cost: '2.00' } })
  await run('/categories?' + new URLSearchParams({ branch_uuid: forbiddenBranch }), { status: 404 })
  await run('/categories?' + new URLSearchParams({ branch_uuid }), { token: uploader, status: 403 })
  const uncategorized = await run('/items?' + new URLSearchParams({ branch_uuid, q: negative.name, uncategorized: 1 }))
  assert.deepEqual(uncategorized.data.map(row => row.uuid), [negative.uuid])
  const report = async (period, reference, entries, approved = true) => {
    const draft = await run('/reports', { method: 'POST', status: 201,
      body: { ...period, external_reference: reference, branch_uuid: branch, source: 'اختبار التحليل', creation_key: randomUUID() } })
    if (!approved) return draft
    const reviewed = await run('/reports/' + draft.uuid, { method: 'PUT', body: { ...period, version: draft.version,
      lines: entries.map(([catalog, quantity, excluded = false], index) => ({ position: index + 1, item_uuid: catalog.uuid, quantity, excluded })) } })
    return run(`/reports/${draft.uuid}/approve`, { method: 'POST', body: { version: reviewed.version, overlap_reason: 'تقرير منفصل لاختبار التحليل' } })
  }
  const original = await report(salesPeriod(0), '@' + stamp, [[profitable, '1.2345'], [negative, '2.0000'], [unsold, '3.0000', true]])
  const multi = await report(salesPeriod(1, 2), 'ممتد ' + stamp, [[profitable, '2.0000']])
  const cancelled = await report(salesPeriod(3), 'ملغى ' + stamp, [[profitable, '15.00']])
  await run(`/reports/${cancelled.uuid}/cancel`, { method: 'POST', body: { version: cancelled.version, reason: 'استبعاد التقرير عند اختبار التحليل' } })
  await report(salesPeriod(3), 'مسودة ' + stamp, [], false)
  await run('/items/' + profitable.uuid, { method: 'PUT', body: { ...itemBody, name: profitable.name,
    sale_price: '25.00', production_cost: '9.00', version: profitable.version } })
  await report(salesPeriod(4), 'سعر لاحق ' + stamp, [[profitable, '0.5000']])
  const draft = await run(`/reports/${original.uuid}/correct`, { method: 'POST',
    body: { version: original.version, creation_key: randomUUID(), reason: 'تصحيح كمية اختبارية' } })
  const corrected = await run(`/reports/${draft.uuid}`, { method: 'PUT', body: { ...salesPeriod(0), version: draft.version,
    lines: [{ position: 1, item_uuid: profitable.uuid, quantity: '1.2500', excluded: false },
      { position: 2, item_uuid: negative.uuid, quantity: '2.0000', excluded: false }] } })
  await run(`/reports/${draft.uuid}/approve`, { method: 'POST', body: { version: corrected.version, overlap_reason: 'اعتماد التصحيح الاختباري' } })
  assert.equal((await run('/reports/' + original.uuid)).status, 'replaced')
  const reportScope = query(0, 3)
  const dashboard = await run('/dashboard' + reportScope + '&compare=custom&compare_from=' + date(3) + '&compare_to=' + date(3))
  assert.deepEqual(dashboard.totals, { quantity: '5.2500', sales: '39.032500', cost: '28.815000',
    profit: '10.217500', margin: '26.1769', average_profit: '1.9461', items: 2 })
  assert.equal(dashboard.approved, 2)
  assert.equal(dashboard.incomplete, 1)
  assert.equal(dashboard.multi_day, 1)
  assert.equal(dashboard.rankings.losses[0].uuid, negative.uuid)
  assert.equal(dashboard.comparison.metrics.sales.percent, null)
  assert.equal(dashboard.comparison.metrics.profit.change, '10.217500')
  assert.equal(dashboard.categories.find(entry => entry.category === null).profit, itemBody.category ? '-6.000000' : '10.217500')
  assert.equal(dashboard.trend.length, 2)
  assert.equal(dashboard.trend[1].to, date(2))
  const partial = await run('/dashboard' + query(1, 1))
  assert.equal(partial.partial, 1)
  assert.equal(partial.approved, 0)
  assert.equal(partial.totals.margin, null)
  const comparison = await run('/dashboard' + query(1, 2, {
    compare: 'custom', compare_from: date(0), compare_to: date(0),
  }))
  assert.equal(comparison.comparison.metrics.quantity.previous, '3.2500')
  assert.equal(comparison.comparison.metrics.quantity.change, '-1.250000')
  assert.equal(comparison.comparison.metrics.profit.previous, '0.237500')
  const week = await run('/dashboard?' + new URLSearchParams({ branch_uuid: branch, preset: 'week', compare: 'previous' }))
  assert.equal(new Date(week.period.from + 'T00:00:00Z').getUTCDay(), 0)
  assert.equal(new Date(week.period.to + 'T00:00:00Z').getUTCDay(), 6)
  assert.equal(Date.parse(week.period.from) - Date.parse(week.comparison.period.to), 86400000)
  const loss = await run('/analytics' + query(0, 3, { kind: 'loss', q: stamp, uncategorized: 1, sort: 'margin' }))
  assert.equal(loss.rows.data[0].uuid, negative.uuid)
  assert.equal(loss.rows.data[0].margin, null)
  const notSold = await run('/analytics' + query(0, 3, { kind: 'unsold', q: stamp }))
  assert.deepEqual(notSold.rows.data.map(row => row.uuid), [unsold.uuid])
  const byMargin = await run('/analytics' + query(0, 3, { q: stamp, sort: 'margin', direction: 'asc' }))
  assert.equal(byMargin.rows.data[0].uuid, profitable.uuid)
  assert.equal(byMargin.rows.data[0].contribution, '158.7227')
  const detail = await run(`/analytics/${profitable.uuid}` + reportScope)
  assert.equal(detail.current.sale_price, '25.00')
  assert.equal(detail.historical_sale_price, '12.0100')
  assert.equal(detail.historical_production_cost, '7.0200')
  assert.equal(detail.history.sale_price.data.length, 2)
  assert.deepEqual(detail.reports.data.map(row => row.uuid), [multi.uuid, draft.uuid])
  const extendedDetail = await run(`/analytics/${profitable.uuid}` + query(0, 4))
  assert.equal(extendedDetail.historical_sale_price, '13.7420')
  assert.equal(extendedDetail.historical_production_cost, '7.2840')
  await run('/dashboard' + query(0, 3, { branch_uuid: forbiddenBranch }), { status: 404 })
  await run(`/analytics/${profitable.uuid}` + query(0, 3, { branch_uuid: forbiddenBranch }), { status: 404 })
  await run('/dashboard' + reportScope, { token: uploader, status: 403 })
  await run('/export' + query(0, 3, { export: 'items' }), { token: reader, status: 403 })
  await run('/export' + query(0, 3, { export: 'items', branch_uuid: forbiddenBranch }), { status: 404 })
  const csv = await run('/export' + query(0, 3, { export: 'items', q: profitable.name }))
  assert.deepEqual([...csv.subarray(0, 3)], [239, 187, 191])
  assert.ok(csv.toString().includes("'=" + profitable.name.slice(1)))
  assert.ok(csv.toString().includes('الإجمالي'))
  assert.ok(!csv.toString().includes(negative.name))
  const reportCsv = (await run('/export' + query(0, 3, { export: 'reports' }))).toString()
  assert.ok(reportCsv.includes("'@" + stamp))
  assert.ok(!reportCsv.includes('ملغى ' + stamp))
  assert.ok(!reportCsv.includes('مسودة ' + stamp))
  if (process.env.ITEM_PROFIT_ANALYTICS_EVIDENCE) {
    writeFileSync(process.env.ITEM_PROFIT_ANALYTICS_EVIDENCE, JSON.stringify({ item: profitable.uuid, from: date(0), to: date(3), stamp }))
  }
})
