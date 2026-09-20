<template>
  <div class="kl-view kl-settings-view">
    <header class="kl-page-header">
      <div><h1 class="kl-page-title">Settings</h1><p class="kl-page-subtitle">Make Mycelium work the way you do.</p></div>
    </header>
    <div class="kl-view-body">
      <section aria-labelledby="appearance-heading" class="kl-settings-section">
        <h2 id="appearance-heading">Interface</h2>
        <div class="kl-settings-row">
          <div><h3>Appearance</h3><p>Choose the appearance of Mycelium in this browser.</p></div>
          <select class="kl-filter" aria-label="Mycelium appearance" :value="theme" @change="setTheme($event.target.value)">
            <option value="dark">Dark</option><option value="light">Light</option>
          </select>
        </div>
      </section>
      <section aria-labelledby="configuration-heading" class="kl-settings-section">
        <h2 id="configuration-heading">Configuration &amp; resources</h2>
        <div class="kl-settings-links">
          <a v-if="networkUrl" class="kl-settings-row" :href="networkUrl"><div><h3>Network</h3><p>Trusted proxy settings and client IP detection.</p></div><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a>
          <router-link class="kl-settings-row" :to="{ name: 'agent-resources' }"><div><h3>Agent resources</h3><p>Inspect the agents, skills and configuration stored on your site.</p></div><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></router-link>
          <a v-if="licenseUrl" class="kl-settings-row" :href="licenseUrl"><div><h3>Product &amp; license information</h3><p>View the current product and licensing information.</p></div><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a>
        </div>
      </section>
      <section aria-labelledby="inspection-heading" class="kl-settings-section">
        <h2 id="inspection-heading">Inspection &amp; troubleshooting</h2>
        <div class="kl-settings-links">
          <router-link class="kl-settings-row" :to="{ name: 'diagnostics' }"><div><h3>Diagnostics</h3><p>Investigate execution, performance and connection evidence.</p></div><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></router-link>
          <router-link class="kl-settings-row" :to="{ name: 'documents', query: { record_scope: 'all' } }"><div><h3>All records</h3><p>Browse the complete collection, including technical and runtime records.</p></div><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></router-link>
        </div>
      </section>
    </div>
  </div>
</template>

<script setup>
import { onMounted, onUnmounted, ref } from 'vue'

const shell = document.getElementById('abilities-kl-app')?.closest('.mycelium-admin-shell')
const links = document.getElementById('abilities-kl-app')?.dataset || {}
const networkUrl = links.myceliumSettingsNetworkUrl || ''
const licenseUrl = links.myceliumSettingsLicenseUrl || ''
const theme = ref(shell?.dataset.theme === 'light' ? 'light' : 'dark')
let observer

function setTheme(value) {
  window.MyceliumAdminShellTheme?.apply(shell, value)
  theme.value = shell?.dataset.theme === 'light' ? 'light' : 'dark'
}

onMounted(() => {
  if (!shell) return
  observer = new MutationObserver(() => { theme.value = shell.dataset.theme === 'light' ? 'light' : 'dark' })
  observer.observe(shell, { attributes: true, attributeFilter: ['data-theme'] })
})
onUnmounted(() => observer?.disconnect())
</script>

<style scoped>
.kl-settings-view .kl-view-body { max-width: 980px; width: 100%; }
.kl-settings-section { margin-bottom: 28px; }
.kl-settings-section h2 { font-size: 15px; font-weight: 500; margin: 0 0 12px; color: var(--text-primary); }
.kl-settings-links, .kl-settings-section > .kl-settings-row { border: 1px solid var(--border-default); border-radius: 7px; overflow: hidden; background: var(--bg-surface); }
#abilities-kl-app .kl-settings-row { display: flex; align-items: center; justify-content: space-between; gap: 20px; padding: 18px 20px; color: var(--text-primary); }
.kl-settings-row + .kl-settings-row { border-top: 1px solid var(--border-default); }
.kl-settings-row h3 { font-size: 14px; font-weight: 500; margin: 0; }
.kl-settings-row p { margin: 5px 0 0; color: var(--text-muted); font-size: 12px; }
.kl-settings-row .dashicons { color: var(--text-muted); flex-shrink: 0; }
#abilities-kl-app a.kl-settings-row:hover { background: var(--bg-hover); opacity: 1; }
@media (max-width: 600px) { #abilities-kl-app .kl-settings-row { padding: 15px; gap: 12px; flex-wrap: wrap; } }
</style>
