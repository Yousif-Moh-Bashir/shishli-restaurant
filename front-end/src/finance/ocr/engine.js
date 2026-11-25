import { createWorker, PSM } from 'tesseract.js'
import { cashierColumns, cropColumn } from './geometry'
import { linesFromBlocks, pairRows } from './rows'

const assets = '/assets/item-profit-ocr/v6'

export async function readCashierPhoto(url, { signal, progress, columns = cashierColumns }) {
  const bitmap = await createImageBitmap(await (await fetch(url, { signal })).blob())
  const columnsRead = {}
  try {
    for (const [key, language] of [['quantity', 'eng+ara'], ['name', 'ara']]) {
      signal.throwIfAborted()
      const worker = await createWorker(language, 1, {
        workerPath: `${assets}/worker.min.js`, corePath: assets, langPath: assets,
        workerBlobURL: false, logger: event => progress(key, event.status, event.progress),
      })
      const terminate = () => worker.terminate()
      signal.addEventListener('abort', terminate, { once: true })
      try {
        signal.throwIfAborted()
        await worker.setParameters({
          tessedit_pageseg_mode: PSM.SINGLE_BLOCK,
          ...(key === 'quantity' ? { tessedit_char_whitelist: '0123456789.٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫' } : {}),
        })
        signal.throwIfAborted()
        const numeric = key === 'quantity'
        const canvas = cropColumn(bitmap, columns[key], numeric ? 112 : 400, numeric ? 1250 : 2500, !numeric && 'local')
        const pending = worker.recognize(canvas, {}, { blocks: true })
        const result = await new Promise((resolve, reject) => {
          const abort = () => reject(signal.reason)
          signal.addEventListener('abort', abort, { once: true })
          pending.then(resolve, reject).finally(() => signal.removeEventListener('abort', abort))
        })
        columnsRead[key] = linesFromBlocks(result.data.blocks).map(line => numeric ? { ...line, y: line.y * 2 } : line)
      } finally {
        signal.removeEventListener('abort', terminate)
        if (!signal.aborted) await terminate()
      }
    }
    return pairRows(columnsRead.name, columnsRead.quantity, 36)
  } finally {
    bitmap.close()
  }
}
