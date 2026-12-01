import { http, unwrap } from '../api/http'

const base = '/finance/item-profits/items'
const analytics = '/finance/item-profits'
export const itemProfitAnalyticsApi = {
  dashboard: (params, signal) => http.get(analytics + '/dashboard', { params, signal }).then(unwrap),
  list: (params, signal) => http.get(analytics + '/analytics', { params, signal }).then(unwrap),
  detail: (uuid, params, signal) => http.get(analytics + '/analytics/' + uuid, { params, signal }).then(unwrap),
  csv: params => http.get(analytics + '/export', { params, responseType: 'blob' }).then(response => response.data),
}
export const itemProfitsApi = {
  categories: (branch_uuid, signal) => http.get(analytics + '/categories', { params: { branch_uuid }, signal }).then(unwrap),
  list: params => http.get(base, { params }).then(unwrap),
  save: (body, uuid) => (uuid ? http.put(`${base}/${uuid}`, body) : http.post(base, body)).then(unwrap),
  history: (uuid, params) => http.get(`${base}/${uuid}/history`, { params }).then(unwrap),
}

const reports = '/finance/item-profits/reports'
export const itemProfitReportsApi = {
  list: params => http.get(reports, { params }).then(unwrap),
  create: body => http.post(reports, body).then(unwrap),
  show: uuid => http.get(`${reports}/${uuid}`).then(unwrap),
  review: (uuid, body) => http.put(`${reports}/${uuid}`, body).then(unwrap),
  rematch: (uuid, version) => http.post(`${reports}/${uuid}/rematch`, { version }).then(unwrap),
  preview: (uuid, lines, signal) => http.post(`${reports}/${uuid}/preview`, { lines }, { signal }).then(unwrap),
  action: (uuid, action, body) => http.post(`${reports}/${uuid}/${action}`, body).then(unwrap),
  upload: (uuid, file) => {
    const body = new FormData()
    body.set('image', file)
    return http.post(`${reports}/${uuid}/images`, body).then(unwrap)
  },
  image: (uuid, image) => http.get(`${reports}/${uuid}/images/${image}`, { responseType: 'blob' }).then(r => r.data),
  excludeImage: (uuid, image) => http.delete(`${reports}/${uuid}/images/${image}`).then(unwrap),
}
