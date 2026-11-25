import { http, unwrap } from '../api/http'

const base = '/finance/item-profits/items'
export const itemProfitsApi = {
  list: params => http.get(base, { params }).then(unwrap),
  save: (body, uuid) => (uuid ? http.put(`${base}/${uuid}`, body) : http.post(base, body)).then(unwrap),
  history: (uuid, params) => http.get(`${base}/${uuid}/history`, { params }).then(unwrap),
}
