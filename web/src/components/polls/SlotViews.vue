<script lang="ts">
export interface SlotItem {
  key: string
  start: string
  end: string
  /** État dit en toutes lettres (« Oui », « Retenu », « 3 oui ») : jamais la couleur seule. */
  text?: string
  icon?: string
  pressed?: boolean
  /** Rien à faire sur ce créneau : il s'affiche en texte, pas en bouton. */
  readonly?: boolean
}
export type SlotView = 'grid' | 'list' | 'calendar' | 'table'
</script>

<script setup lang="ts">
import { computed, defineAsyncComponent, ref, useSlots } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFormat } from '../../composables/useFormat'
import { byDay } from '../../domain/polls'
import BaseButton from '../ui/BaseButton.vue'
import BaseIcon from '../ui/BaseIcon.vue'
import SegmentedControl from '../ui/SegmentedControl.vue'

/**
 * Des créneaux, en grille (jours en colonnes, heures en lignes), en liste ou sur un calendrier ; le parent peut ajouter un tableau et fournir
 * sa propre liste. Le choix de présentation est gardé sur l'appareil.
 */
const SlotCalendar = defineAsyncComponent(() => import('./SlotCalendar.vue'))
const props = defineProps<{
  items: SlotItem[]
  /** Nom de l'ensemble, pour les lecteurs d'écran. */
  label: string
  /** Clé sous laquelle le choix de présentation est retenu. */
  memory: string
  initial?: SlotView
  table?: boolean
  /** Occupé ailleurs : montré sur le calendrier, pour situer. */
  busy?: { start: string; end: string }[]
}>()
const emit = defineEmits<{ pick: [key: string] }>()
const slots = useSlots()
const { t } = useI18n()
const fmt = useFormat()

const names = computed<SlotView[]>(() => ['grid', 'list', 'calendar', ...(props.table ? (['table'] as SlotView[]) : [])])
const storageKey = `oscar.slotView.${props.memory}`
const stored = (() => { try { return localStorage.getItem(storageKey) as SlotView | null } catch { return null } })()
const view = ref<SlotView>(stored && ['grid', 'list', 'calendar', 'table'].includes(stored) ? stored : (props.initial ?? 'grid'))
function setView(v: SlotView) {
  view.value = v
  try { localStorage.setItem(storageKey, v) } catch { /* choix non retenu, sans conséquence */ }
}
const options = computed(() => names.value.map((v) => ({ value: v, label: t(`polls.views.${v}`) })))

const clockOf = (v: string) => fmt.time(v)
const rangeOf = (s: SlotItem) => `${clockOf(s.start)} – ${clockOf(s.end)}`
const days = computed(() => byDay(props.items))
/** Lignes de la grille : chaque plage horaire une seule fois, dans l'ordre de la journée. */
const rows = computed(() => {
  const minutes = (v: string) => new Date(v).getHours() * 60 + new Date(v).getMinutes()
  const by = new Map<string, number>()
  for (const s of props.items) by.set(rangeOf(s), minutes(s.start) * 10000 + minutes(s.end))
  return [...by.entries()].sort((a, b) => a[1] - b[1]).map(([label]) => label)
})
const cells = computed(() => days.value.map((d) => new Map(d.slots.map((s) => [rangeOf(s), s]))))
const full = (s: SlotItem) => `${fmt.dateLong(s.start)}, ${rangeOf(s)}${s.text ? `, ${s.text}` : ''}`
</script>

<template>
  <div class="slot-views">
    <SegmentedControl :model-value="view" :options="options" :label="t('polls.views.label')" @update:model-value="(v) => setView(v as SlotView)" />
    <p v-if="!items.length" class="muted">{{ t('polls.views.empty') }}</p>

    <div v-else-if="view === 'grid'" class="scroll" role="region" :aria-label="t('polls.views.gridOf', { label })" tabindex="0">
      <table class="grid">
        <caption class="sr-only">{{ label }}</caption>
        <thead>
          <tr>
            <th scope="col" class="hour"><span class="sr-only">{{ t('polls.views.hours') }}</span></th>
            <th v-for="d in days" :key="d.day" scope="col">{{ fmt.date(d.day) }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in rows" :key="r">
            <th scope="row" class="hour">{{ r }}</th>
            <td v-for="(d, n) in days" :key="d.day">
              <template v-if="cells[n].get(r)">
                <span v-if="cells[n].get(r)!.readonly" class="cell still">
                  <BaseIcon v-if="cells[n].get(r)!.icon" :name="cells[n].get(r)!.icon!" :size="16" /><span>{{ cells[n].get(r)!.text }}</span>
                </span>
                <button
                  v-else type="button" class="cell btn" :aria-pressed="cells[n].get(r)!.pressed" :aria-label="full(cells[n].get(r)!)"
                  @click="emit('pick', cells[n].get(r)!.key)"
                >
                  <BaseIcon v-if="cells[n].get(r)!.icon" :name="cells[n].get(r)!.icon!" :size="16" /><span>{{ cells[n].get(r)!.text }}</span>
                </button>
              </template>
              <span v-else class="none"><span aria-hidden="true">·</span><span class="sr-only">{{ t('polls.views.noSlot') }}</span></span>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <template v-else-if="view === 'list'">
      <slot v-if="slots.list" name="list" />
      <div v-for="d in days" v-else :key="d.day" class="day">
        <p class="day-name">{{ fmt.dateLong(d.day) }}</p>
        <div class="cluster">
          <template v-for="s in d.slots" :key="s.key">
            <span v-if="s.readonly" class="cell still"><BaseIcon v-if="s.icon" :name="s.icon" :size="16" />{{ rangeOf(s) }} · {{ s.text }}</span>
            <BaseButton v-else :icon="s.icon" :pressed="s.pressed" :aria-label="full(s)" :label="s.text ? `${rangeOf(s)} · ${s.text}` : rangeOf(s)" @click="emit('pick', s.key)" />
          </template>
        </div>
      </div>
    </template>

    <SlotCalendar v-else-if="view === 'calendar'" :items="items" :busy="busy" @pick="(k: string) => emit('pick', k)" />
    <slot v-else name="table" />
  </div>
</template>

<style scoped>
.slot-views { display: grid; gap: var(--space-3); justify-items: start; min-width: 0; }
.slot-views > :not(:first-child) { justify-self: stretch; min-width: 0; }
.scroll { overflow: auto; max-height: min(65vh, 640px); border: var(--bw) solid var(--c-border); border-radius: var(--radius-md); background: var(--c-surface); }
.grid { width: max-content; min-width: 100%; border-collapse: separate; border-spacing: 0; }
.grid th, .grid td { padding: var(--space-1); border-bottom: 1px solid var(--c-border); text-align: center; }
.grid thead th { position: sticky; top: 0; z-index: 2; background: var(--c-surface-2); font-weight: 700; padding: var(--space-2) var(--space-3); white-space: nowrap; }
.grid thead th::first-letter { text-transform: uppercase; }
.grid .hour { position: sticky; left: 0; z-index: 1; background: var(--c-surface); text-align: right; white-space: nowrap; font-size: var(--fs-sm); font-weight: 600; padding-inline: var(--space-3); }
.grid thead .hour { z-index: 3; background: var(--c-surface-2); }
.grid .cell { width: 100%; min-width: 112px; }
.cell { display: inline-flex; align-items: center; justify-content: center; gap: var(--space-1); font-size: var(--fs-sm); }
.cell.still { min-height: var(--target); color: var(--c-text); padding: 0 var(--space-2); }
.none { color: var(--c-text-muted); }
.day { display: grid; gap: var(--space-2); margin-bottom: var(--space-3); }
.day-name { font-weight: 700; }
.day-name::first-letter { text-transform: uppercase; }
</style>
