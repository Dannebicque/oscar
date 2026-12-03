<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, api } from '../api'
import BaseButton from '../components/ui/BaseButton.vue'
import BaseCard from '../components/ui/BaseCard.vue'
import BaseDialog from '../components/ui/BaseDialog.vue'
import Callout from '../components/ui/Callout.vue'
import PageHeader from '../components/ui/PageHeader.vue'
import RadioGroup from '../components/ui/RadioGroup.vue'
import RecipientInput from '../components/ui/RecipientInput.vue'
import SelectField from '../components/ui/SelectField.vue'
import SuggestBadge from '../components/ui/SuggestBadge.vue'
import TextField from '../components/ui/TextField.vue'
import TextareaField from '../components/ui/TextareaField.vue'
import SlotViews, { type SlotItem } from '../components/polls/SlotViews.vue'
import { useFormat } from '../composables/useFormat'
import { mergeSlots, slotKey } from '../domain/polls'
import type { PollInput, PollMode, PollVisibility, SlotCriteria, SlotSuggestion, TimeSlot } from '../domain/types'
import { useAccountsStore } from '../stores/accounts'
import { useUiStore } from '../stores/ui'

/** Préparer un sondage (F-90 à F-93) : demander des créneaux en une phrase, les valider, puis envoyer après une confirmation nominative. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const fmt = useFormat()
const ui = useUiStore()
const accounts = useAccountsStore()

const id = ref(typeof route.params.id === 'string' ? route.params.id : '')
const form = reactive({ title: '', location: '', description: '', message: '', mode: 'vote' as PollMode, visibility: 'hidden' as PollVisibility, calendarId: '', mailAccountId: '' })
const recipients = ref<string[]>([])
const slots = ref<TimeSlot[]>([])
const sentence = ref('')
const suggestion = ref<SlotSuggestion | null>(null)
const criteria = ref<SlotCriteria | null>(null)
/** Créneaux proposés que l'utilisateur écarte avant de valider. */
const skipped = ref(new Set<string>())
const manual = reactive({ date: '', from: '', to: '' })
const errors = ref<Record<string, string>>({})
const busy = ref(false)
const confirming = ref(false)
const limit = reactive({ date: '', time: '18:00' })
/** Ce qui est déjà pris, pour situer les créneaux sur le calendrier. */
const taken = ref<{ start: string; end: string }[]>([])

onMounted(async () => {
  if (!accounts.loaded) await accounts.load()
  api.agenda.events().then((e) => { taken.value = e.map((x) => ({ start: x.start, end: x.end })) }).catch(() => { /* le calendrier se passe de ce repère */ })
  if (id.value) {
    try {
      const p = await api.polls.get(id.value)
      if (p.status !== 'draft') { await router.replace(`/sondages/${p.id}`); return }
      Object.assign(form, { title: p.title, location: p.location, description: p.description, message: p.message, mode: p.mode, visibility: p.visibility, calendarId: p.calendarId ?? '', mailAccountId: p.mailAccountId ?? '' })
      recipients.value = p.invitees.map((i) => i.email)
      slots.value = p.slots.map((s) => ({ start: s.start, end: s.end }))
      if (p.deadline) {
        const d = new Date(p.deadline)
        limit.date = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
        limit.time = d.toTimeString().slice(0, 5)
      }
    } catch { ui.notify(t('common.actionFailed'), { tone: 'error' }) }
  }
  form.calendarId ||= accounts.calendar.find((c) => !c.personal)?.id ?? accounts.calendar[0]?.id ?? ''
  form.mailAccountId ||= accounts.mail[0]?.id ?? ''
  if (!id.value) form.message = t('polls.defaultMessage')
})

const modes = computed(() => (['vote', 'booking'] as PollMode[]).map((v) => ({ value: v, label: t(`polls.modes.${v}`), help: t(`polls.modeHelp.${v}`) })))
const visibilities = computed(() => (['hidden', 'counts', 'names'] as PollVisibility[]).map((v) => ({ value: v, label: t(`polls.visibility.${v}`) })))
const calendars = computed(() => accounts.calendar.map((c) => ({ value: c.id, label: c.label })))
const mailboxes = computed(() => accounts.mail.map((a) => ({ value: a.id, label: a.address })))
const ready = computed(() => accounts.calendar.length > 0 && accounts.mail.length > 0)

const proposed = computed<SlotItem[]>(() => (suggestion.value?.slots ?? []).map((s) => {
  const on = !skipped.value.has(slotKey(s))
  return { key: slotKey(s), start: s.start, end: s.end, pressed: on, icon: on ? 'check' : 'plus', text: t(on ? 'polls.slots.kept' : 'polls.slots.skipped') }
}))
const retained = computed<SlotItem[]>(() => slots.value.map((s) => ({ key: slotKey(s), start: s.start, end: s.end, icon: 'x', text: t('polls.slots.removeShort') })))
const kept = computed(() => (suggestion.value?.slots ?? []).filter((s) => !skipped.value.has(slotKey(s))))
function toggle(key: string) {
  const next = new Set(skipped.value)
  if (!next.delete(key)) next.add(key)
  skipped.value = next
}

const fail = (e: unknown) => ui.notify(e instanceof ApiError && e.status !== 0 && e.message ? e.message : t('common.actionFailed'), { tone: 'error' })

async function suggest(query: { sentence?: string; criteria?: SlotCriteria }) {
  busy.value = true
  try {
    suggestion.value = await api.polls.suggest(query)
    criteria.value = JSON.parse(JSON.stringify(suggestion.value.criteria)) as SlotCriteria
    skipped.value = new Set()
  } catch (e) { fail(e) } finally { busy.value = false }
}
function accept() {
  slots.value = mergeSlots(slots.value, kept.value)
  ui.notify(t('polls.slots.added', { n: kept.value.length }, kept.value.length))
  suggestion.value = null
}
function toggleWeekday(d: number) {
  const c = criteria.value!
  c.weekdays = c.weekdays.includes(d) ? c.weekdays.filter((x) => x !== d) : [...c.weekdays, d].sort()
}
const weekday = (d: number) => fmt.dateLong(`2026-06-0${d}`).split(' ')[0] // le 1er juin 2026 est un lundi
function exclusion(e: SlotCriteria['excluded'][number]): string {
  const parts: string[] = []
  if (e.date) parts.push(e.dateTo ? `${fmt.date(e.date)} → ${fmt.date(e.dateTo)}` : fmt.date(e.date))
  if (e.weekday) parts.push(weekday(e.weekday))
  if (e.from && e.to) parts.push(`${e.from} – ${e.to}`)
  return parts.join(', ')
}
function addManual() {
  const start = new Date(`${manual.date}T${manual.from}`)
  const end = new Date(`${manual.date}T${manual.to}`)
  if (!(end > start) || start <= new Date()) { ui.notify(t('polls.slots.badManual'), { tone: 'error' }); return }
  slots.value = mergeSlots(slots.value, [{ start: start.toISOString(), end: end.toISOString() }])
  manual.from = manual.to = ''
}

function payload(): PollInput {
  return { ...form, deadline: limit.date ? new Date(`${limit.date}T${limit.time || '23:59'}`).toISOString() : null, slots: slots.value, invitees: recipients.value.map((email) => ({ email })) }
}
async function save(): Promise<boolean> {
  errors.value = {}
  busy.value = true
  try {
    const p = id.value ? await api.polls.update(id.value, payload()) : await api.polls.create(payload())
    id.value = p.id
    return true
  } catch (e) {
    const field = e instanceof ApiError ? (e.data as { field?: string } | undefined)?.field : undefined
    if (field) errors.value = { [field]: (e as Error).message }
    fail(e)
    return false
  } finally { busy.value = false }
}
async function saveDraft() {
  if (!(await save())) return
  ui.notify(t('polls.saved'))
  await router.push(`/sondages/${id.value}`)
}
async function send() {
  confirming.value = false
  if (!(await save())) return
  busy.value = true
  try {
    const out = await api.polls.send(id.value)
    ui.notify(out.failed.length ? t('polls.someFailed', { who: out.failed.join(', ') }) : t('polls.sent'), { tone: out.failed.length ? 'error' : 'success' })
    await router.push(`/sondages/${id.value}`)
  } catch (e) { fail(e) } finally { busy.value = false }
}
const canSend = computed(() => !!form.title.trim() && slots.value.length > 0 && recipients.value.length > 0)
</script>

<template>
  <PageHeader :title="t(id ? 'polls.editTitle' : 'polls.new')">
    <BaseButton icon="chevronLeft" :label="t('common.back')" @click="router.push('/sondages')" />
  </PageHeader>

  <Callout v-if="accounts.loaded && !ready" tone="warn" icon="alert" :level="2" :title="t('polls.needAccounts')">
    <template #actions><BaseButton :label="t('nav.settings')" @click="router.push('/reglages')" /></template>
  </Callout>

  <form class="edit stack" novalidate @submit.prevent="confirming = canSend">
    <BaseCard class="stack" aria-labelledby="pe-what">
      <h2 id="pe-what">{{ t('polls.sections.what') }}</h2>
      <TextField id="pe-title" v-model="form.title" :label="t('polls.fields.title')" :error="errors.title" required />
      <TextField id="pe-location" v-model="form.location" :label="t('polls.fields.location')" />
      <TextareaField id="pe-desc" v-model="form.description" :label="t('polls.fields.description')" :rows="3" :error="errors.description" />
      <RadioGroup v-model="form.mode" name="pe-mode" :legend="t('polls.fields.mode')" :options="modes" />
    </BaseCard>

    <BaseCard class="stack" aria-labelledby="pe-slots">
      <h2 id="pe-slots">{{ t('polls.sections.slots') }}</h2>
      <TextareaField id="pe-sentence" v-model="sentence" :label="t('polls.slots.ask')" :placeholder="t('polls.slots.example')" :rows="2" />
      <div><BaseButton variant="ai" icon="bulb" :disabled="busy || !sentence.trim()" :label="t('polls.slots.propose')" @click="suggest({ sentence })" /></div>

      <Callout v-if="suggestion && criteria" tone="ai" :level="3">
        <div class="stack">
          <p class="cluster"><SuggestBadge :ai="suggestion.ai" /><strong>{{ t('polls.slots.understood') }}</strong></p>
          <p v-if="suggestion.assumed.length" class="hint">{{ t('polls.slots.assumed', { what: suggestion.assumed.map((a) => t(`polls.slots.assumedWhat.${a}`)).join(', ') }) }}</p>
          <div class="grid">
            <TextField id="pc-duration" :model-value="criteria.duration" type="number" min="5" max="720" :label="t('polls.slots.duration')" @update:model-value="criteria!.duration = Number($event)" />
            <TextField id="pc-from" v-model="criteria.from" type="date" :label="t('polls.slots.from')" />
            <TextField id="pc-to" v-model="criteria.to" type="date" :label="t('polls.slots.to')" />
          </div>
          <div v-for="(r, n) in criteria.ranges" :key="n" class="grid">
            <TextField :id="`pc-a${n}`" v-model="r[0]" type="time" :label="t('polls.slots.hourFrom', { n: n + 1 })" />
            <TextField :id="`pc-b${n}`" v-model="r[1]" type="time" :label="t('polls.slots.hourTo', { n: n + 1 })" />
          </div>
          <div class="cluster" role="group" :aria-label="t('polls.slots.weekdays')">
            <BaseButton v-for="d in 7" :key="d" :pressed="criteria.weekdays.includes(d)" :label="weekday(d)" @click="toggleWeekday(d)" />
          </div>
          <div v-if="criteria.excluded.length" class="cluster">
            <strong>{{ t('polls.slots.except') }}</strong>
            <BaseButton v-for="(e, n) in criteria.excluded" :key="n" icon="x" :label="t('polls.slots.removeExclusion', { what: exclusion(e) })" @click="criteria!.excluded.splice(n, 1)" />
          </div>
          <div><BaseButton icon="refresh" :disabled="busy" :label="t('polls.slots.recompute')" @click="suggest({ criteria: criteria! })" /></div>

          <p role="status">{{ t('polls.slots.found', { n: suggestion.slots.length }, suggestion.slots.length) }}<span v-if="suggestion.busy" class="busy-count">{{ t('polls.slots.busy', { n: suggestion.busy }, suggestion.busy) }}</span></p>
          <p v-if="suggestion.truncated" class="hint">{{ t('polls.slots.truncated') }}</p>
          <SlotViews v-if="suggestion.slots.length" :items="proposed" :busy="taken" :label="t('polls.slots.proposed')" memory="proposed" @pick="toggle" />
          <div class="cluster">
            <BaseButton variant="primary" icon="check" :disabled="!kept.length" :label="t('polls.slots.accept', { n: kept.length }, kept.length)" @click="accept" />
            <BaseButton :label="t('common.ignore')" @click="suggestion = null" />
          </div>
        </div>
      </Callout>

      <fieldset class="grid manual">
        <legend>{{ t('polls.slots.manual') }}</legend>
        <TextField id="pm-date" v-model="manual.date" type="date" :label="t('polls.slots.date')" />
        <TextField id="pm-from" v-model="manual.from" type="time" :label="t('polls.slots.start')" />
        <TextField id="pm-to" v-model="manual.to" type="time" :label="t('polls.slots.end')" />
        <BaseButton icon="plus" :disabled="!manual.date || !manual.from || !manual.to" :label="t('common.add')" @click="addManual" />
      </fieldset>

      <h3>{{ t('polls.slots.retained', { n: slots.length }, slots.length) }}</h3>
      <p v-if="errors.slots" class="error-text" role="alert">{{ errors.slots }}</p>
      <SlotViews v-if="slots.length" :items="retained" :busy="taken" :label="t('polls.slots.retainedLabel')" memory="retained" initial="list" @pick="(k: string) => (slots = slots.filter((x) => slotKey(x) !== k))" />
      <SelectField id="pe-cal" v-model="form.calendarId" :label="t('polls.fields.calendar')" :options="calendars" :hint="t('polls.fields.calendarHint')" :error="errors.calendarId" />
    </BaseCard>

    <BaseCard class="stack" aria-labelledby="pe-who">
      <h2 id="pe-who">{{ t('polls.sections.who') }}</h2>
      <div class="field">
        <label for="pe-to">{{ t('polls.fields.recipients') }}</label>
        <RecipientInput id="pe-to" v-model="recipients" :label="t('polls.fields.recipients')" :invalid="!!errors.invitees" />
        <p v-if="errors.invitees" class="error-text" role="alert">{{ errors.invitees }}</p>
      </div>
      <SelectField id="pe-mail" v-model="form.mailAccountId" :label="t('polls.fields.mailbox')" :options="mailboxes" :error="errors.mailAccountId" />
      <TextareaField id="pe-message" v-model="form.message" :label="t('polls.fields.message')" :hint="t('polls.fields.messageHint')" :rows="4" />
      <div class="grid">
        <TextField id="pe-limit-date" v-model="limit.date" type="date" :label="t('polls.deadline.date')" :hint="t('polls.deadline.hint')" :error="errors.deadline" />
        <TextField id="pe-limit-time" v-model="limit.time" type="time" :label="t('polls.deadline.time')" />
      </div>
      <SelectField id="pe-vis" v-model="form.visibility" :label="t('polls.fields.visibility')" :options="visibilities" />
    </BaseCard>

    <div class="cluster">
      <BaseButton type="submit" variant="primary" icon="send" :disabled="busy || !ready || !canSend" :label="t('polls.sendTo', { n: recipients.length }, recipients.length)" />
      <BaseButton :disabled="busy || !ready || !form.title.trim() || !slots.length" :label="t('polls.saveDraft')" @click="saveDraft" />
    </div>
  </form>

  <BaseDialog :open="confirming" :title="t('polls.confirmSend.title')" @close="confirming = false">
    <p>{{ t('polls.confirmSend.text', { n: slots.length }, slots.length) }}</p>
    <ul><li v-for="r in recipients" :key="r">{{ r }}</li></ul>
    <template #footer>
      <BaseButton :label="t('common.cancel')" @click="confirming = false" />
      <BaseButton variant="primary" icon="send" :disabled="busy" :label="t('common.send')" @click="send" />
    </template>
  </BaseDialog>
</template>

<style scoped>
.edit { max-width: 1040px; margin-top: var(--space-4); }
.grid { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: end; }
.manual { border: 0; margin: 0; padding: 0; }
.manual legend { font-weight: 700; margin-bottom: var(--space-2); }
.busy-count { margin-inline-start: var(--space-2); }
h3::first-letter { text-transform: uppercase; }
</style>
