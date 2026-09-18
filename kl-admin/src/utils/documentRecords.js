export const CREATABLE_DOCUMENT_TYPES = [
  'skill', 'agent', 'knowledge', 'course', 'config',
  'diagnostic', 'boot', 'essence', 'template',
  'site-identity', 'site-state', 'capabilities',
]

export const ALL_DOCUMENT_TYPES = [
  ...CREATABLE_DOCUMENT_TYPES,
  'transcript', 'approval-grant', 'precondition-rule', 'agent-job', 'job-result', 'chat-session',
]

export const SITE_DOCUMENT_TYPES = ['essence', 'site-identity', 'site-state']

export function documentScope(scope) {
  if (scope === 'all') return { title: 'All records', types: ALL_DOCUMENT_TYPES }
  if (scope === 'site') return { title: 'About this site', types: SITE_DOCUMENT_TYPES }
  return { title: 'Documents', types: CREATABLE_DOCUMENT_TYPES }
}
