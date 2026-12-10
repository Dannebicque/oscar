<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFormat } from '../../composables/useFormat'
import type { Connection } from '../../domain/types'
import { useSettingsStore } from '../../stores/settings'
import { useSystemStore } from '../../stores/system'
import { useUiStore } from '../../stores/ui'
import BaseButton from '../ui/BaseButton.vue'
import BaseDialog from '../ui/BaseDialog.vue'
import BaseIcon from '../ui/BaseIcon.vue'

/** Barre d'état toujours visible (F-77) : messagerie, agendas et assistant IA avec le mode utilisé. */
const { t } = useI18n()
const system = useSystemStore()
const settings = useSettingsStore()
const ui = useUiStore()
const fmt = useFormat()
const selected = ref<Connection | null>(null)

const ICON = { ok: 'checkCircle', syncing: 'refresh', error: 'alert' } as const
const name = (c: Connection) => t(`status.${c.id}`)
const label = (c: Connection) => (c.id === 'ai' ? t(`status.aiMode.${settings.s.aiMode}`) : name(c))
const shortName = (c: Connection) => t(`status.short.${c.id === 'ai' ? settings.s.aiMode : c.id}`)
const stateText = (c: Connection) => (c.state === 'ok' && c.id !== 'ai' ? t('status.okShort') : t(`status.${c.state}`))
/** Détail au survol ; le clic ouvre la fenêtre (clavier et tactile). */
const hint = (c: Connection) => `${label(c)} : ${stateText(c)}\n${c.lastOk ? t('status.lastOk', { when: fmt.dateTime(c.lastOk) }) : t('status.neverOk')}`

async function retry(c: Connection) {
  await system.syncNow()
  const next = system.connections.find((x) => x.id === c.id) ?? c
  selected.value = next
  if (next.state === 'error') ui.notify(t('status.retryFailed', { name: name(next) }), { tone: 'error' })
  else ui.notify(t('status.retryOk', { name: name(next) }))
}
</script>

<template>
  <section class="status" :aria-label="t('status.label')">
    <ul class="conns">
      <li v-for="c in system.connections" :key="c.id">
        <button type="button" class="conn" :class="c.state" :title="hint(c)" :aria-label="`${label(c)} : ${stateText(c)}. ${t('status.details')}`" @click="selected = c">
          <BaseIcon :name="ICON[c.state]" :size="14" class="state" />
          <span>{{ shortName(c) }}</span>
          <span v-if="c.state !== 'ok'" class="txt">· {{ stateText(c) }}</span>
        </button>
      </li>
    </ul>
    <p v-if="system.lastSync" class="sync">{{ t('status.lastSync', { time: fmt.time(system.lastSync) }) }}</p>
    <RouterLink to="/journal" class="journal">{{ t('status.journal') }}</RouterLink>
  </section>

  <BaseDialog :open="selected !== null" :title="selected ? label(selected) : ''" @close="selected = null">
    <template v-if="selected">
      <p>{{ selected.detail }}</p>
      <p class="muted">{{ selected.lastOk ? t('status.lastOk', { when: fmt.dateTime(selected.lastOk) }) : t('status.neverOk') }}</p>
    </template>
    <template #footer>
      <BaseButton v-if="selected && selected.state === 'error'" variant="primary" icon="refresh" :disabled="system.syncing" :label="t('status.retry')" @click="retry(selected)" />
      <RouterLink v-if="selected && selected.state === 'error'" to="/journal" @click="selected = null">{{ t('status.journal') }}</RouterLink>
      <BaseButton :label="t('common.close')" @click="selected = null" />
    </template>
  </BaseDialog>
</template>

<style scoped>
/* Discrète : l'état (forme et couleur de l'icône) et un nom en petit ; le détail au survol ou au clic (F-77). */
.status { --bar-h: 32px; grid-area: status; position: sticky; bottom: 0; z-index: 5; display: flex; align-items: center; gap: var(--space-3); padding: 0 var(--space-3); background: var(--c-surface-2); border-top: 1px solid var(--c-border); font-size: 0.75rem; color: var(--c-text-muted); }
.conns { display: flex; gap: var(--space-1); flex: 1; min-width: 0; overflow-x: auto; }
.conn { display: inline-flex; align-items: center; gap: 5px; min-height: var(--bar-h); padding: 0 var(--space-2); border: 0; background: transparent; border-radius: var(--radius-sm); color: inherit; font: inherit; white-space: nowrap; cursor: pointer; }
.conn:hover { color: var(--c-text); background: var(--c-surface); }
.conn:focus-visible { outline-offset: -3px; }
.conn.ok .state { color: var(--c-success); }
.conn.syncing .state { color: var(--c-warn); }
.conn.error { color: var(--c-danger); font-weight: 700; }
.sync { white-space: nowrap; }
.journal { min-height: var(--bar-h); display: inline-flex; align-items: center; color: inherit; }
/* Au doigt, les cibles reprennent leurs 44 px. */
@media (pointer: coarse) { .status { --bar-h: var(--target); } }
@media (max-width: 720px) { .status { padding: 0 var(--space-2); gap: var(--space-2); } .conn { padding: 0 var(--space-1); } .conn .txt, .sync { display: none; } }
</style>
