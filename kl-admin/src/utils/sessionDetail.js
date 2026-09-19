export function positiveDocumentId(value) {
  if (typeof value === 'number') return Number.isSafeInteger(value) && value > 0 ? value : null
  if (typeof value === 'string' && /^\d+$/.test(value)) {
    const id = Number(value)
    return Number.isSafeInteger(id) && id > 0 ? id : null
  }
  return null
}

export function documentReferences(value) {
  const values = Array.isArray(value) ? value : value === null || value === undefined ? [] : [value]

  return values.map((reference, index) => {
    const id = positiveDocumentId(reference) || (reference && typeof reference === 'object' ? positiveDocumentId(reference.id) : null)
    const title = reference && typeof reference === 'object' && typeof reference.title === 'string'
      ? reference.title.trim()
      : ''
    let label = title || (id ? `#${id}` : '')

    if (!label) {
      try {
        label = typeof reference === 'string' ? reference : JSON.stringify(reference)
      } catch {
        label = String(reference)
      }
    }

    return { id, label: label || 'Unknown reference', key: `${id || 'reference'}-${index}` }
  })
}

export function sessionDurationMinutes(session) {
  const duration = session?.duration_minutes
  if (duration !== null && duration !== undefined && !(typeof duration === 'string' && !duration.trim())) {
    const recorded = Number(duration)
    if (Number.isFinite(recorded) && recorded >= 0) return recorded
  }

  const started = Date.parse(session?.started_at || '')
  const ended = Date.parse(session?.ended_at || '')
  if (!Number.isFinite(started) || !Number.isFinite(ended) || ended < started) return null
  return Math.round((ended - started) / 60000)
}
