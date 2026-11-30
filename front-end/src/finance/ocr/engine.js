import { createWorker, PSM } from 'tesseract.js'
import { cashierColumns, cropCell, cropColumn } from './geometry'
import { hasFixedDecimals, linesFromBlocks, pairRows, readQuantity, verifyQuantity } from './rows'

const assets = '/assets/item-profit-ocr/v6'
const digits = '0123456789.٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹٫'

function recognize(worker, canvas, signal, blocks = false) {
  signal.throwIfAborted()
  return new Promise((resolve, reject) => {
    const abort = () => reject(signal.reason)
    signal.addEventListener('abort', abort, { once: true })
    worker.recognize(canvas, {}, { blocks }).then(result => resolve(result.data), reject)
      .finally(() => signal.removeEventListener('abort', abort))
  })
}

function cellRadius(lines, fallback) {
  const gaps = lines.slice(1).map((line, index) => line.y - lines[index].y).filter(gap => gap > fallback)
    .sort((a, b) => a - b)
  return Math.min(fallback * 1.4, (gaps[Math.floor(gaps.length / 2)] ?? fallback * 2.35) * 0.43)
}

async function refineQuantities(worker, lines, original, alternate, signal) {
  const radius = cellRadius(lines, 16)
  const fixedDecimals = hasFixedDecimals(lines)
  await worker.setParameters({ tessedit_pageseg_mode: PSM.SINGLE_LINE })
  const result = []
  let retries = 0
  for (const line of lines) {
    const value = readQuantity(line.text)
    const suspicious = !value || line.confidence < 85 || (fixedDecimals && !value.includes('.'))
    const candidates = []
    if (suspicious && retries++ < 40) {
      for (const column of [original, alternate]) {
        candidates.push(await recognize(worker, cropCell(column, line.y, radius, 3), signal))
      }
    }
    result.push(verifyQuantity(line, candidates, fixedDecimals))
  }
  return result
}

async function recoverMissingNames(worker, names, quantities, canvas, alternate, signal) {
  const radius = cellRadius(names, 34)
  const gaps = quantities.filter(quantity => readQuantity(quantity.text) &&
    names.every(name => Math.abs(name.y - quantity.y) > 36)).slice(0, 12)
  if (!gaps.length) return names
  await worker.setParameters({ tessedit_pageseg_mode: PSM.SINGLE_LINE })
  const result = [...names]
  for (const { y } of gaps) {
    const candidates = []
    for (const column of [canvas, alternate]) {
      const data = await recognize(worker, cropCell(column, y, radius), signal)
      const text = data.text.trim()
      if (/\p{Script=Arabic}/u.test(text) && !text.includes('\n') && data.confidence >= 70) {
        candidates.push({ text, y, confidence: Math.min(79, data.confidence) })
      }
    }
    if (candidates.length) result.push(candidates[0])
  }
  return result
}

export async function readCashierPhoto(url, { signal, progress, columns = cashierColumns }) {
  const bitmap = await createImageBitmap(await (await fetch(url, { signal })).blob())
  const columnsRead = {}
  const originals = {}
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
        const numeric = key === 'quantity'
        await worker.setParameters({
          tessedit_pageseg_mode: PSM.SINGLE_BLOCK,
          ...(numeric ? { tessedit_char_whitelist: digits } : {}),
        })
        const width = numeric ? 112 : 400
        const height = numeric ? 1250 : 2500
        const canvas = cropColumn(bitmap, columns[key], width, height, !numeric && 'local')
        originals[key] = cropColumn(bitmap, columns[key], width, height, 'original')
        const alternate = cropColumn(bitmap, columns[key], numeric ? 112 : 320, height, numeric ? 'local' : false)
        const data = await recognize(worker, canvas, signal, true)
        const lines = linesFromBlocks(data.blocks)
        columnsRead[key] = numeric
          ? (await refineQuantities(worker, lines, canvas, alternate, signal)).map(line => ({ ...line, y: line.y * 2 }))
          : await recoverMissingNames(worker, lines, columnsRead.quantity, canvas, alternate, signal)
      } finally {
        signal.removeEventListener('abort', terminate)
        if (!signal.aborted) await terminate()
      }
    }
    const nameRadius = cellRadius(columnsRead.name, 34)
    const quantityRadius = cellRadius(columnsRead.quantity, 32) / 2
    return pairRows(columnsRead.name, columnsRead.quantity, 36).map(row => ({
      ...row,
      nameCrop: cropCell(originals.name, row.y, nameRadius).toDataURL('image/jpeg', 0.78),
      quantityCrop: cropCell(originals.quantity, row.quantityY / 2, quantityRadius).toDataURL('image/jpeg', 0.78),
    }))
  } finally {
    bitmap.close()
  }
}
