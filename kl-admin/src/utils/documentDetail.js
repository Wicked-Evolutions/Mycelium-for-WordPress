export function confirmedPublishResult(result) {
  return Boolean(result && Number.isInteger(Number(result.post_id)) && Number(result.post_id) > 0)
}

export function revisionChangedBy(changedBy) {
  const id = Number(changedBy)
  return Number.isInteger(id) && id > 0 ? `User #${id}` : 'System'
}
