export function observationBulkOutcome(selectedIds, result) {
  const errors = Array.isArray(result?.errors) ? [...result.errors] : []
  const failed = new Set(errors.map((error) => Number(error.id)))
  const processed = Number(result?.processed)
  const confirmedIds = selectedIds.filter((id) => !failed.has(Number(id)))
  const complete = Number.isFinite(processed) && processed >= 0 && processed === confirmedIds.length

  if (!complete) {
    errors.push({
      id: 'selection',
      error: 'The bulk response did not identify every changed finding. Reload before retrying.',
    })
  }

  return {
    processed: Number.isFinite(processed) && processed >= 0 ? processed : 0,
    errors,
    confirmedIds: complete ? confirmedIds : [],
    retainedIds: complete ? selectedIds.filter((id) => failed.has(Number(id))) : [...selectedIds],
  }
}

export function sinceForDays(value, now = Date.now()) {
  const days = Number(value)
  if (!Number.isFinite(days) || days <= 0) return ''
  return new Date(now - days * 86400000).toISOString().slice(0, 19).replace('T', ' ')
}
