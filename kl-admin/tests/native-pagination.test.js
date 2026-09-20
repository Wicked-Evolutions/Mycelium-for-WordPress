import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import vm from 'node:vm'

const source = await readFile(new URL('../../src/Admin/assets/cockpit-shell.js', import.meta.url), 'utf8')

for (const blocked of [false, true]) {
  test(`native size changes respect ${blocked ? 'blocked' : 'allowed'} link navigation`, () => {
    const listeners = new Map()
    const followed = []
    const current = '/wp-admin/admin.php?page=mycelium&per_page=20&ability_page=3'
    const selected = '/wp-admin/admin.php?page=mycelium&per_page=300&ability_page=1'
    let removed = false
    const select = {
      value: selected,
      getAttribute: () => current,
      closest: selector => selector === '[data-mycelium-page-size]' ? select : null,
      parentElement: { appendChild: () => {} },
    }
    const document = {
      readyState: 'complete',
      querySelectorAll: () => [],
      addEventListener(type, fn) { listeners.set(type, [...(listeners.get(type) || []), fn]) },
      createElement() {
        return {
          closest: () => null,
          click() {
            const event = { target: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true } }
            for (const listener of listeners.get('click') || []) listener(event)
            if (!event.defaultPrevented) followed.push(this.href)
          },
          remove() { removed = true },
        }
      },
    }
    document.addEventListener('click', event => { if (blocked) event.preventDefault() })
    const window = { localStorage: { getItem: () => 'dark', setItem: () => {} } }
    vm.runInNewContext(source, { window, document })
    for (const listener of listeners.get('change')) listener({ target: select })
    assert.deepEqual(followed, blocked ? [] : [selected])
    assert.equal(select.value, current)
    assert.equal(removed, true)
  })
}
