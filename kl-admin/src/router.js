import { createRouter, createWebHashHistory } from 'vue-router'

// Shared shell handoff for packages C and E. These are ordinary hash-query
// contracts, not new REST parameters or finished views:
//   #/documents                         default document library
//   #/documents?record_scope=site       About this site's stored records
//   #/documents?record_scope=all        complete records browser
//   #/sessions?document_id=<id>         a document's related sessions
//   #/sessions?session=<numeric-id>     selected session summary from Overview
//   #/observations?document_id=<id>     a document's related findings
// Package E consumes the relationship queries in its own slice. They are kept
// explicit here so a document view never claims a generic activity page is filtered.
const routes = [
  { path: '/', redirect: '/documents' },
  { path: '/dashboard', name: 'dashboard', component: () => import('./views/Dashboard.vue') },
  { path: '/settings', name: 'settings', component: () => import('./views/Settings.vue') },
  { path: '/agent-resources', name: 'agent-resources', component: () => import('./views/AgentResources.vue') },
  { path: '/diagnostics', name: 'diagnostics', component: () => import('./views/Diagnostics.vue') },
  { path: '/documents', name: 'documents', component: () => import('./views/Documents.vue') },
  { path: '/documents/:id', name: 'document-detail', component: () => import('./views/DocumentDetail.vue') },
  { path: '/sessions', name: 'sessions', component: () => import('./views/Sessions.vue') },
  { path: '/activity', name: 'activity', component: () => import('./views/Activity.vue') },
  { path: '/observations', name: 'observations', component: () => import('./views/Observations.vue') },
  { path: '/tags', name: 'tags', component: () => import('./views/Tags.vue') },
]

export default createRouter({
  history: createWebHashHistory(),
  routes,
})
