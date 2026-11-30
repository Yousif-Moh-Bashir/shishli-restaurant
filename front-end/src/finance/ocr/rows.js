export function linesFromBlocks(blocks) {
  return (blocks ?? []).flatMap(block => block.paragraphs.flatMap(paragraph => paragraph.lines))
    .filter(line => line.text.trim()).map(line => ({
      text: line.text.trim(), y: (line.bbox.y0 + line.bbox.y1) / 2, confidence: line.confidence,
    })).sort((a, b) => a.y - b.y)
}

export function readQuantity(text) {
  const normalized = text.replace(/[٠-٩۰-۹]/g, digit => String(digit.charCodeAt(0) & 15))
    .replace(/٫/g, '.').trim()
  return /^\d{1,10}(?:\.\d{1,4})?$/.test(normalized) && Number(normalized) > 0 ? normalized : null
}

export function hasFixedDecimals(lines) {
  const values = lines.map(line => readQuantity(line.text)).filter(Boolean)
  return values.length >= 3 && values.filter(value => /\.\d{2}$/.test(value)).length / values.length >= 0.75
}

export function verifyQuantity(line, readings, fixedDecimals) {
  const original = readQuantity(line.text)
  const candidates = readings.map(reading => ({ value: readQuantity(reading.text), confidence: reading.confidence }))
    .filter(candidate => candidate.value && candidate.confidence >= 75)
  const decimal = fixedDecimals && original && !original.includes('.') && candidates.find(({ value }) =>
    /\.\d{2}$/.test(value) && value.replace('.', '') === original)
  const consistent = candidates.find(({ value }) => value === original)
  return {
    ...line,
    text: decimal ? decimal.value : line.text,
    needsReview: decimal ? false : !original || (fixedDecimals && !original.includes('.')) ||
      (line.confidence < 85 && !consistent) || candidates.some(({ value }) => value !== original),
  }
}

export function pairRows(names, quantities, tolerance = 18) {
  const nearest = (target, candidates) => candidates.reduce((best, row) =>
    Math.abs(row.y - target.y) < Math.abs((best?.y ?? Infinity) - target.y) ? row : best, null)
  const used = new Set()
  const rows = names.map(name => {
    const candidate = nearest(name, quantities)
    const quantity = candidate && Math.abs(candidate.y - name.y) <= tolerance &&
      nearest(candidate, names) === name ? candidate : null
    if (quantity) used.add(quantity)
    const value = readQuantity(quantity?.text ?? '')
    return { name: name.text, quantity: value, y: name.y, quantityY: quantity?.y ?? name.y,
      quantityReview: !value || (quantity.needsReview ?? quantity.confidence < 85),
      uncertain: name.confidence < 80 || !value || (quantity.needsReview ?? quantity.confidence < 85) }
  })
  for (const quantity of quantities) {
    if (!used.has(quantity)) rows.push({ name: '', quantity: readQuantity(quantity.text), y: quantity.y,
      quantityY: quantity.y, quantityReview: quantity.needsReview ?? quantity.confidence < 85, uncertain: true })
  }
  return rows.sort((a, b) => a.y - b.y)
}
