import { createReadStream, readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'

const prefix = '/assets/item-profit-ocr/v6/'
const files = {
  'worker.min.js': 'tesseract.js/dist/worker.min.js',
  'eng.traineddata.gz': '@tesseract.js-data/eng/4.0.0_best_int/eng.traineddata.gz',
  'ara.traineddata.gz': '@tesseract.js-data/ara/4.0.0_best_int/ara.traineddata.gz',
}
for (const core of ['tesseract-core-lstm', 'tesseract-core-simd-lstm']) {
  for (const extension of ['wasm.js', 'wasm']) files[`${core}.${extension}`] = `tesseract.js-core/${core}.${extension}`
}
const resolve = relative => fileURLToPath(new URL(`../../../node_modules/${relative}`, import.meta.url))

export function cashierOcrAssets() {
  return {
    name: 'cashier-ocr-assets',
    generateBundle() {
      for (const [name, path] of Object.entries(files)) {
        this.emitFile({ type: 'asset', fileName: prefix.slice(1) + name, source: readFileSync(resolve(path)) })
      }
    },
    configureServer(server) {
      server.middlewares.use((request, response, next) => {
        const name = (request.url ?? '').split('?')[0].slice(prefix.length)
        if (!request.url?.startsWith(prefix) || !Object.hasOwn(files, name)) return next()
        response.setHeader('Content-Type', name.endsWith('.js') ? 'text/javascript' : 'application/octet-stream')
        createReadStream(resolve(files[name])).pipe(response)
      })
    },
  }
}
