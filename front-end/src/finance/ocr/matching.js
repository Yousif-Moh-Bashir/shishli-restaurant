export const normalizeArabic = value => value.normalize('NFKC').replace(/[\u064b-\u065f\u0670\u0640]/g, '')
  .replace(/[أإآٱ]/g, 'ا').replace(/ى/g, 'ي').replace(/\s+/g, ' ').trim()

function unique(items) {
  return items.length === 1 ? items[0] : null
}

export function matchItem(text, items) {
  const name = text.trim()
  if (!name) return { item: null, suggestions: [] }
  for (const test of [
    item => item.name === name,
    item => item.aliases.includes(name),
    item => [item.name, ...item.aliases].some(alias => normalizeArabic(alias) === normalizeArabic(name)),
  ]) {
    const matches = items.filter(test)
    if (matches.length) return { item: unique(matches), suggestions: matches.slice(0, 5) }
  }
  const words = new Set(normalizeArabic(name).split(' '))
  const suggestions = items.map(item => {
    const tokens = normalizeArabic(item.name).split(' ')
    const score = tokens.filter(token => words.has(token)).length / Math.max(words.size, tokens.length)
    return { item, score }
  }).filter(entry => entry.score >= 0.35).sort((a, b) => b.score - a.score).slice(0, 5).map(entry => entry.item)
  return { item: null, suggestions }
}
