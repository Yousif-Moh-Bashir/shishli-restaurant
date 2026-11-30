// A starting layout for the folded cashier report. Coordinates are editable per page.
export const cashierColumns = {
  quantity: [[0.318, 0.126], [0.411, 0.126], [0.398, 0.923], [0.302, 0.923]],
  name: [[0.535, 0.146], [0.704, 0.115], [0.701, 0.964], [0.526, 0.928]],
}

export function cropColumn(bitmap, corners, width, height, enhanced, makeCanvas = () => document.createElement('canvas')) {
  const original = makeCanvas()
  const scale = Math.min(1, 1800 / Math.max(bitmap.width, bitmap.height))
  original.width = Math.round(bitmap.width * scale)
  original.height = Math.round(bitmap.height * scale)
  const source = original.getContext('2d', { willReadFrequently: true })
  source.drawImage(bitmap, 0, 0, original.width, original.height)
  const pixels = source.getImageData(0, 0, original.width, original.height).data
  const canvas = makeCanvas()
  canvas.width = width
  canvas.height = height
  const target = canvas.getContext('2d')
  const output = target.createImageData(width, height)
  const [tl, tr, br, bl] = corners
  const interpolate = (a, b, fraction) => a + (b - a) * fraction
  const stride = width + 1
  const sums = enhanced === 'local' ? new Float64Array(stride * (height + 1)) : null
  for (let y = 0; y < height; y++) {
    const v = y / height
    const lx = interpolate(tl[0], bl[0], v), ly = interpolate(tl[1], bl[1], v)
    const rx = interpolate(tr[0], br[0], v), ry = interpolate(tr[1], br[1], v)
    for (let x = 0; x < width; x++) {
      const u = x / width
      const sx = Math.min(original.width - 1, Math.round(interpolate(lx, rx, u) * original.width))
      const sy = Math.min(original.height - 1, Math.round(interpolate(ly, ry, u) * original.height))
      const index = (sy * original.width + sx) * 4
      const dest = (y * width + x) * 4
      const gray = pixels[index] * 0.299 + pixels[index + 1] * 0.587 + pixels[index + 2] * 0.114
      const value = enhanced === true ? (gray - 65) * 2.8 : gray
      output.data[dest] = output.data[dest + 1] = output.data[dest + 2] = value
      if (enhanced === 'original') {
        output.data[dest] = pixels[index]
        output.data[dest + 1] = pixels[index + 1]
        output.data[dest + 2] = pixels[index + 2]
      }
      output.data[dest + 3] = 255
      if (sums) {
        const index = (y + 1) * stride + x + 1
        sums[index] = gray + sums[index - 1] + sums[index - stride] - sums[index - stride - 1]
      }
    }
  }
  if (sums) {
    const radius = Math.max(8, Math.round(height / 125))
    for (let y = 0; y < height; y++) {
      const top = Math.max(0, y - radius), bottom = Math.min(height, y + radius + 1)
      for (let x = 0; x < width; x++) {
        const left = Math.max(0, x - radius), right = Math.min(width, x + radius + 1)
        const background = (sums[bottom * stride + right] - sums[top * stride + right] -
          sums[bottom * stride + left] + sums[top * stride + left]) / ((bottom - top) * (right - left))
        const dest = (y * width + x) * 4
        const value = 255 + (output.data[dest] - background + 4) * 7
        output.data[dest] = output.data[dest + 1] = output.data[dest + 2] = value
      }
    }
  }
  target.putImageData(output, 0, 0)
  return canvas
}

export function cropCell(column, y, radius, scale = 1) {
  const top = Math.max(0, Math.floor(y - radius))
  const height = Math.min(column.height - top, Math.ceil(radius * 2))
  const canvas = document.createElement('canvas')
  const margin = 8
  canvas.width = column.width * scale + 2 * margin
  canvas.height = height * scale + 2 * margin
  const context = canvas.getContext('2d')
  context.fillStyle = '#fff'
  context.fillRect(0, 0, canvas.width, canvas.height)
  context.drawImage(column, 0, top, column.width, height, margin, margin, column.width * scale, height * scale)
  return canvas
}
