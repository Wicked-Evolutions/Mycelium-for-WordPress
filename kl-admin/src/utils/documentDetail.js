export function confirmedPublishResult(result) {
  return Boolean(result && Number.isInteger(Number(result.post_id)) && Number(result.post_id) > 0)
}

export function revisionChangedBy(changedBy) {
  const id = Number(changedBy)
  return Number.isInteger(id) && id > 0 ? `User #${id}` : 'System'
}

export function documentContextQuery(query = {}) {
  if (query.record_scope === 'agent-resources') {
    return { record_scope: 'agent-resources', resource_type: ['agent', 'skill', 'config'].includes(query.resource_type) ? query.resource_type : 'agent' }
  }
  return ['all', 'site'].includes(query.record_scope) ? { record_scope: query.record_scope } : {}
}
