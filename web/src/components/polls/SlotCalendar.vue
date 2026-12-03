<script setup lang="ts">
import type { CalendarApi, EventClickArg } from '@fullcalendar/core'
import frLocale from '@fullcalendar/core/locales/fr'
import interactionPlugin from '@fullcalendar/interaction'
import timeGridPlugin from '@fullcalendar/timegrid'
import FullCalendar from '@fullcalendar/vue3'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BaseButton from '../ui/BaseButton.vue'
import BaseIcon from '../ui/BaseIcon.vue'
import type { SlotItem } from './SlotViews.vue'

/** Les créneaux sur une semaine (FullCalendar, habillé comme l'agenda). On passe de semaine en semaine parmi celles qui en ont. */
const props = defineProps<{ items: SlotItem[]; busy?: { start: string; end: string }[] }>()
const emit = defineEmits<{ pick: [key: string] }>()
const { t, locale } = useI18n()
const cal = ref<InstanceType<typeof FullCalendar> | null>(null)
const api = (): CalendarApi | undefined => cal.value?.getApi()

const monday = (v: string) => { const d = new Date(v); d.setHours(0, 0, 0, 0); d.setDate(d.getDate() - ((d.getDay() + 6) % 7)); return d.getTime() }
const weeks = computed(() => [...new Set(props.items.map((s) => monday(s.start)))].sort((a, b) => a - b))
const week = ref(0)
function go(step: number) {
  week.value = Math.min(Math.max(week.value + step, 0), weeks.value.length - 1)
  api()?.gotoDate(new Date(weeks.value[week.value]))
}
const title = computed(() => t('polls.views.weekOf', { date: new Date(weeks.value[Math.min(week.value, weeks.value.length - 1)] ?? Date.now()).toLocaleDateString(locale.value, { day: 'numeric', month: 'long' }) }))

const pad = (n: number) => `${String(Math.min(24, Math.max(0, n))).padStart(2, '0')}:00:00`
const options = computed(() => {
  const hours = props.items.flatMap((s) => [new Date(s.start).getHours(), Math.ceil(new Date(s.end).getHours() + new Date(s.end).getMinutes() / 60)])
  const shortest = Math.min(...props.items.map((s) => (Date.parse(s.end) - Date.parse(s.start)) / 60_000))
  const days = new Set(props.items.map((s) => new Date(s.start).getDay()))
  return {
    plugins: [timeGridPlugin, interactionPlugin],
    initialView: 'timeGridWeek',
    initialDate: new Date(weeks.value[0] ?? Date.now()),
    locales: [frLocale],
    locale: locale.value,
    firstDay: 1,
    headerToolbar: false as const,
    height: 'auto',
    allDaySlot: false,
    hiddenDays: [0, 6].filter((d) => !days.has(d)),
    slotMinTime: pad(Math.min(...hours)),
    slotMaxTime: pad(Math.max(...hours)),
    slotDuration: shortest <= 20 ? '00:15:00' : '00:30:00',
    slotLabelInterval: '01:00:00',
    slotLabelFormat: { hour: '2-digit' as const, minute: '2-digit' as const, hour12: false },
    eventTimeFormat: { hour: '2-digit' as const, minute: '2-digit' as const, hour12: false },
    eventInteractive: true,
    slotEventOverlap: false,
    events: [
      ...(props.busy ?? []).map((b, i) => ({ id: `busy-${i}`, title: t('polls.views.busy'), start: b.start, end: b.end, classNames: ['ev-busy'], extendedProps: { icon: 'lock', key: '' } })),
      ...props.items.map((s) => ({
        id: s.key, title: s.text ?? '', start: s.start, end: s.end, classNames: [s.pressed ? 'ev-on' : 'ev-slot'],
        extendedProps: { icon: s.icon, key: s.readonly ? '' : s.key },
      })),
    ],
    eventClick: (a: EventClickArg) => { if (a.event.extendedProps.key) emit('pick', a.event.extendedProps.key as string) },
  }
})
</script>

<template>
  <div class="slot-cal">
    <div class="cluster">
      <BaseButton icon-only icon="chevronLeft" :label="t('polls.views.previous')" :disabled="week <= 0" @click="go(-1)" />
      <strong aria-live="polite">{{ title }}</strong>
      <BaseButton icon-only icon="chevronRight" :label="t('polls.views.next')" :disabled="week >= weeks.length - 1" @click="go(1)" />
    </div>
    <div class="grid-wrap">
      <FullCalendar ref="cal" :options="options">
        <template #eventContent="arg">
          <div class="ev">
            <BaseIcon v-if="arg.event.extendedProps.icon" :name="arg.event.extendedProps.icon" :size="12" />
            <span class="t">{{ arg.timeText }}</span>
            <span class="l">{{ arg.event.title }}</span>
          </div>
        </template>
      </FullCalendar>
    </div>
  </div>
</template>

<style>
.slot-cal { display: grid; gap: var(--space-3); min-width: 0; }
.slot-cal .grid-wrap { overflow-x: auto; }
.slot-cal .fc {
  --fc-page-bg-color: var(--c-surface); --fc-border-color: var(--c-border); --fc-today-bg-color: transparent;
  --fc-neutral-bg-color: var(--c-surface-2); --fc-event-text-color: var(--c-text);
  min-width: 460px; color: var(--c-text); background: var(--c-surface); font-family: var(--font-sans);
}
.slot-cal .fc a { color: inherit; text-decoration: none; }
.slot-cal .fc .fc-timegrid-slot { height: 44px; }
.slot-cal .fc .fc-timegrid-slot-label-cushion { font-size: var(--fs-sm); color: var(--c-text-muted); }
.slot-cal .fc-event { cursor: pointer; border-radius: var(--radius-sm); box-shadow: none; }
.slot-cal .fc-event.ev-slot { background: var(--c-surface); border: 1px solid var(--c-border-strong); }
.slot-cal .fc-event.ev-on { background: var(--c-primary-soft); border: 2px solid var(--c-primary); --fc-event-text-color: var(--c-on-primary-soft); color: var(--c-on-primary-soft); }
.slot-cal .fc-event.ev-busy { background: var(--c-surface-2); border: 1px dashed var(--c-border-strong); cursor: default; --fc-event-text-color: var(--c-text-muted); }
.slot-cal .fc-event:focus-visible { outline: 3px solid var(--c-focus); outline-offset: 1px; z-index: 5; }
.slot-cal .ev { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 4px; padding: 0 4px; overflow: hidden; height: 100%; font-size: 0.75rem; line-height: 1.2; }
.slot-cal .ev .t { font-weight: 700; }
</style>
