export const normalizeArabic = value => value.normalize('NFKC').replace(/[\u064b-\u065f\u0670\u0640]/g, '')
  .replace(/[أإآٱ]/g, 'ا').replace(/ى/g, 'ي').replace(/\s+/g, ' ').trim().toLowerCase()

const distinguishing = [
  ['لحم', 'دجاج'],
  ['نصف', 'ربع', 'كيلو', 'نفر', 'سندوتش'],
]
const equivalentWords = { نص: 'نصف', سندوش: 'سندوتش', ساندوتش: 'سندوتش' }

function tokens(text) {
  return new Set(text.split(/\s+/).map(token => equivalentWords[token] ?? token))
}

function editSimilarity(left, right) {
  let previous = Array.from({ length: right.length + 1 }, (_, index) => index)
  for (let i = 1; i <= left.length; i++) {
    const current = [i]
    for (let j = 1; j <= right.length; j++) {
      current[j] = Math.min(previous[j] + 1, current[j - 1] + 1, previous[j - 1] + Number(left[i - 1] !== right[j - 1]))
    }
    previous = current
  }
  return 1 - previous[right.length] / Math.max(left.length, right.length, 1)
}

function rank(name, candidate) {
  const source = tokens(name)
  const target = tokens(candidate)
  let score = [...source].filter(token => target.has(token)).length / Math.max(source.size, target.size)
  score = score * 0.32 + editSimilarity(name, candidate) * 0.68
  for (const group of distinguishing) {
    const left = group.filter(word => source.has(word))
    const right = group.filter(word => target.has(word))
    if (left.length && right.length && left.some(word => !right.includes(word))) score -= 0.5
    else if (left.length !== right.length) score -= 0.12
  }
  return score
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
    if (matches.length === 1) return { item: matches[0], suggestions: [] }
    if (matches.length > 1) return { item: null, suggestions: matches.slice(0, 3) }
  }
  const normalized = normalizeArabic(name)
  const suggestions = items.map(item => {
    const score = Math.max(...[item.name, ...item.aliases].map(candidate => rank(normalized, normalizeArabic(candidate))))
    return { item, score }
  }).filter(entry => entry.score >= 0.35).sort((a, b) => b.score - a.score).slice(0, 3).map(entry => entry.item)
  return { item: null, suggestions }
}
