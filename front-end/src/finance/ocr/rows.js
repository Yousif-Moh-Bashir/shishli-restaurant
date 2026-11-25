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
    return { name: name.text, quantity: value, y: name.y,
      uncertain: name.confidence < 80 || !value || quantity.confidence < 85 }
  })
  for (const quantity of quantities) {
    if (!used.has(quantity)) rows.push({ name: '', quantity: readQuantity(quantity.text), y: quantity.y, uncertain: true })
  }
  return rows.sort((a, b) => a.y - b.y)
}
