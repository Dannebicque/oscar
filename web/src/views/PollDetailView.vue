<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, api } from '../api'
import BaseButton from '../components/ui/BaseButton.vue'
import BaseCard from '../components/ui/BaseCard.vue'
import BaseDialog from '../components/ui/BaseDialog.vue'
import Callout from '../components/ui/Callout.vue'
import CheckboxField from '../components/ui/CheckboxField.vue'
import ErrorState from '../components/ui/ErrorState.vue'
import PageHeader from '../components/ui/PageHeader.vue'
import RecipientInput from '../components/ui/RecipientInput.vue'
import BaseIcon from '../components/ui/BaseIcon.vue'
import SuggestBadge from '../components/ui/SuggestBadge.vue'
import ToneChip from '../components/ui/ToneChip.vue'
import SlotViews, { type SlotItem } from '../components/polls/SlotViews.vue'
import TextField from '../components/ui/TextField.vue'
import TextareaField from '../components/ui/TextareaField.vue'
import { useFormat } from '../composables/useFormat'
import { STATUS_CHIP, bestSlot } from '../domain/polls'
import type { Poll, PollInviteeRow, PollResult, PollSlotRow } from '../domain/types'
import { useUiStore } from '../stores/ui'

/** Gérer un sondage (F-95) : réponses, date retenue, relance d'une invitation, clôture, annulation. Rien ne part sans clic. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const fmt = useFormat()
const ui = useUiStore()
const id = String(route.params.id)

const poll = ref<Poll | null>(null)
const loading = ref(true)
const failed = ref(false)
const busy = ref(false)
const calendarFailures = ref(0)
const added = ref<string[]>([])
type Pending = { kind: 'send' } | { kind: 'choose'; slot: PollSlotRow } | { kind: 'cancel' } | { kind: 'close' } | { kind: 'delete' } | { kind: 'add' }
const pending = ref<Pending | null>(null)
const notify = ref(true)
const limit = reactive({ date: '', time: '18:00' })
/** Relances : rien n'est coché d'avance ; chacune se lit et se coche, puis une confirmation nomme les destinataires (F-97). */
const reminding = ref<'review' | 'confirm' | null>(null)
const ticked = ref(new Set<string>())
const note = ref('')
const remindable = computed(() => poll.value?.invitees.filter((i) => i.remindable) ?? [])
const chosen = computed(() => remindable.value.filter((i) => ticked.value.has(i.id)))
function openReminders() { ticked.value = new Set(); note.value = t('polls.remind.default'); reminding.value = 'review' }
function tick(id: string, on: boolean) {
  const next = new Set(ticked.value)
  if (on) next.add(id)
  else next.delete(id)
  ticked.value = next
}
async function remind() {
  const ids = chosen.value.map((i) => i.id)
  reminding.value = null
  await run(() => api.polls.remind(id, ids, note.value), t('polls.remind.done', { n: ids.length }, ids.length))
}
function saveDeadline(value: string | null) { return run(() => api.polls.setDeadline(id, value), t('polls.deadline.saved')) }
const setLimit = () => saveDeadline(new Date(`${limit.date}T${limit.time || '23:59'}`).toISOString())

const items = computed<SlotItem[]>(() => (poll.value?.slots ?? []).map((s) => {
  const p = poll.value!
  const chosenOne = s.id === p.chosenSlotId
  const text = p.mode === 'booking' ? (s.bookedBy ? nameOf(s.bookedBy) : t('polls.detail.free')) : t('polls.countsShort', { yes: s.yes, maybe: s.maybe })
  return {
    key: s.id, start: s.start, end: s.end, pressed: chosenOne || !!s.bookedBy, readonly: !(p.status === 'open' && p.mode === 'vote'),
    icon: chosenOne ? 'checkCircle' : s.id === best.value ? 'bulb' : p.mode === 'booking' ? (s.bookedBy ? 'user' : 'clock') : 'users',
    text: chosenOne ? `${t('polls.answer.chosen')} · ${text}` : s.id === best.value ? `${t('common.oscarBadge')} · ${text}` : text,
  }
}))
function pickSlot(key: string) {
  const slot = poll.value?.slots.find((s) => s.id === key)
  if (slot) ask({ kind: 'choose', slot })
}
const cellOf = (i: PollInviteeRow, s: PollSlotRow) => (poll.value?.mode === 'booking' ? (s.bookedBy === i.id ? 'yes' : null) : (i.answers[s.id] ?? null))
const ANSWER_ICON = { yes: 'check', maybe: 'hourglass', no: 'x' } as const

async function load() {
  loading.value = true
  failed.value = false
  try {
    poll.value = await api.polls.get(id)
    if (poll.value.deadline) {
      const d = new Date(poll.value.deadline)
      limit.date = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
      limit.time = d.toTimeString().slice(0, 5)
    }
  } catch { failed.value = true } finally { loading.value = false }
}
onMounted(load)

const when = (s: PollSlotRow) => `${fmt.dateLong(s.start)}, ${fmt.time(s.start)} – ${fmt.time(s.end)}`
const best = computed(() => (poll.value?.status === 'open' && poll.value.mode === 'vote' ? bestSlot(poll.value.slots) : null))
const answered = computed(() => poll.value?.invitees.filter((i) => i.respondedAt).length ?? 0)
const nameOf = (inviteeId: string) => poll.value?.invitees.find((i) => i.id === inviteeId)?.name ?? ''
const namesFor = (s: PollSlotRow, answer: 'yes' | 'maybe') => (poll.value?.invitees ?? []).filter((i) => i.answers[s.id] === answer).map((i) => i.name).join(', ')
const emails = computed(() => poll.value?.invitees.map((i) => i.email) ?? [])

async function run(action: () => Promise<PollResult>, done: string) {
  pending.value = null
  busy.value = true
  try {
    const out = await action()
    poll.value = out.poll
    calendarFailures.value = out.calendarFailures ?? 0
    ui.notify(out.failed.length ? t('polls.someFailed', { who: out.failed.join(', ') }) : done, { tone: out.failed.length ? 'error' : 'success' })
  } catch (e) {
    ui.notify(e instanceof ApiError && e.status !== 0 && e.message ? e.message : t('common.actionFailed'), { tone: 'error' })
  } finally { busy.value = false }
}
async function confirm() {
  const p = pending.value
  if (!p) return
  if (p.kind === 'send') return run(() => api.polls.send(id), t('polls.sent'))
  if (p.kind === 'choose') return run(() => api.polls.choose(id, p.slot.id, notify.value), t('polls.detail.chosenDone'))
  if (p.kind === 'cancel') return run(() => api.polls.cancel(id, notify.value), t('polls.detail.cancelled'))
  if (p.kind === 'close') return run(() => api.polls.close(id), t('polls.detail.closed'))
  if (p.kind === 'add') { const list = added.value; added.value = []; return run(() => api.polls.addInvitees(id, list), t('polls.sent')) }
  pending.value = null
  busy.value = true
  try {
    await api.polls.remove(id)
    ui.notify(t('polls.detail.deleted'))
    await router.push('/sondages')
  } catch (e) {
    ui.notify(e instanceof ApiError && e.message ? e.message : t('common.actionFailed'), { tone: 'error' })
  } finally { busy.value = false }
}
function ask(p: Pending) {
  notify.value = p.kind === 'choose'
  pending.value = p
}
async function copy(i: PollInviteeRow) {
  try { await navigator.clipboard.writeText(i.link); ui.notify(t('polls.detail.copied', { who: i.name })) } catch { ui.notify(t('common.actionFailed'), { tone: 'error' }) }
}
const recipientsOf = computed(() => (pending.value?.kind === 'add' ? added.value : emails.value))
const showRecipients = computed(() => !!pending.value && (pending.value.kind === 'send' || pending.value.kind === 'add' || ((pending.value.kind === 'choose' || pending.value.kind === 'cancel') && notify.value)))
</script>

<template>
  <PageHeader :title="poll?.title ?? t('polls.title')">
    <BaseButton icon="chevronLeft" :label="t('common.back')" @click="router.push('/sondages')" />
  </PageHeader>
  <p v-if="loading" class="muted" role="status">{{ t('common.loading') }}</p>
  <ErrorState v-else-if="failed" @retry="load" />
  <div v-else-if="poll" class="detail stack">
    <p class="cluster">
      <ToneChip :tone="STATUS_CHIP[poll.status].tone" :icon="STATUS_CHIP[poll.status].icon" :label="t(`polls.status.${poll.status}`)" />
      <ToneChip tone="neutral" :icon="poll.mode === 'booking' ? 'user' : 'users'" :label="t(`polls.modes.${poll.mode}`)" />
      <span class="muted">{{ t('polls.summary', { done: answered, total: poll.invitees.length, slots: poll.slots.length }) }}</span>
    </p>
    <Callout v-if="calendarFailures" tone="danger" icon="alert" :level="2" role="alert" :title="t('polls.detail.calendarFailed')">
      <template #actions><BaseButton icon="refresh" :disabled="busy" :label="t('common.retry')" @click="run(() => api.polls.syncCalendar(id), t('polls.detail.calendarOk'))" /></template>
    </Callout>
    <div class="cluster">
      <template v-if="poll.status === 'draft'">
        <BaseButton variant="primary" icon="send" :disabled="busy || !poll.invitees.length" :label="t('polls.sendTo', { n: poll.invitees.length }, poll.invitees.length)" @click="ask({ kind: 'send' })" />
        <BaseButton icon="edit" :label="t('polls.detail.edit')" @click="router.push(`/sondages/${id}/modifier`)" />
      </template>
      <BaseButton v-if="poll.status === 'open'" icon="lock" :disabled="busy" :label="t('polls.detail.close')" @click="ask({ kind: 'close' })" />
      <BaseButton v-if="poll.status === 'open' || poll.status === 'closed'" icon="x" variant="danger" :disabled="busy" :label="t('polls.detail.cancel')" @click="ask({ kind: 'cancel' })" />
      <BaseButton v-if="poll.status !== 'open'" icon="trash" :disabled="busy" :label="t('common.remove')" @click="ask({ kind: 'delete' })" />
    </div>

    <BaseCard v-if="poll.status === 'open'" class="stack" aria-labelledby="pd-limit">
      <h2 id="pd-limit">{{ t('polls.deadline.title') }}</h2>
      <p>
        <ToneChip v-if="poll.deadline" :tone="poll.accepting ? 'info' : 'warn'" :icon="poll.accepting ? 'clock' : 'lock'" :label="t(poll.accepting ? 'polls.deadline.before' : 'polls.deadline.passed', { date: fmt.dateTime(poll.deadline) })" />
        <span v-else class="muted">{{ t('polls.deadline.none') }}</span>
      </p>
      <form class="fields" @submit.prevent="setLimit">
        <TextField id="pd-date" v-model="limit.date" type="date" :label="t('polls.deadline.date')" />
        <TextField id="pd-time" v-model="limit.time" type="time" :label="t('polls.deadline.time')" />
        <BaseButton type="submit" :disabled="busy || !limit.date" :label="t('common.save')" />
        <BaseButton v-if="poll.deadline" icon="x" :disabled="busy" :label="t('polls.deadline.remove')" @click="saveDeadline(null)" />
      </form>
    </BaseCard>

    <Callout v-if="remindable.length" tone="ai" :level="2">
      <p class="cluster"><SuggestBadge /><span>{{ t('polls.remind.suggest', { n: remindable.length }, remindable.length) }}</span></p>
      <template #actions><BaseButton icon="send" :disabled="busy" :label="t('polls.remind.review')" @click="openReminders" /></template>
    </Callout>

    <section class="stack" aria-labelledby="pd-slots">
      <h2 id="pd-slots">{{ t('polls.sections.slots') }}</h2>
      <p v-if="poll.status === 'open'" class="hint">{{ t('polls.detail.heldHint') }}</p>
      <p v-if="best" class="cluster"><SuggestBadge /><span class="muted">{{ when(poll.slots.find((s) => s.id === best)!) }} {{ t('polls.detail.best') }}</span></p>
      <SlotViews :items="items" :label="t('polls.sections.slots')" memory="detail" table @pick="pickSlot">
        <template #list>
          <ul class="rows">
            <li v-for="s in poll.slots" :key="s.id" class="row line" :class="{ hot: s.id === poll.chosenSlotId }">
              <div class="main">
                <strong>{{ when(s) }}</strong>
                <span class="cluster">
                  <ToneChip v-if="s.id === poll.chosenSlotId" tone="success" icon="checkCircle" :label="t('polls.answer.chosen')" />
                  <template v-if="poll.mode === 'booking'">
                    <ToneChip v-if="s.bookedBy" tone="success" icon="user" :label="t('polls.detail.bookedBy', { who: nameOf(s.bookedBy) })" />
                    <ToneChip v-else tone="neutral" icon="clock" :label="t('polls.detail.free')" />
                  </template>
                  <span v-else>{{ t('polls.counts', { yes: s.yes, maybe: s.maybe, no: s.no }) }}</span>
                  <SuggestBadge v-if="s.id === best" />
                </span>
                <span v-if="poll.mode === 'vote' && s.yes" class="muted">{{ t('polls.answers.yes') }} : {{ namesFor(s, 'yes') }}</span>
                <span v-if="poll.mode === 'vote' && s.maybe" class="muted">{{ t('polls.answers.maybe') }} : {{ namesFor(s, 'maybe') }}</span>
              </div>
              <BaseButton v-if="poll.status === 'open' && poll.mode === 'vote'" icon="check" :disabled="busy" :label="t('polls.detail.choose')" @click="ask({ kind: 'choose', slot: s })" />
            </li>
          </ul>
        </template>
        <template #table>
          <div class="scroll" role="region" :aria-label="t('polls.views.matrix')" tabindex="0">
            <table class="matrix">
              <caption class="sr-only">{{ t('polls.views.matrix') }}</caption>
              <thead>
                <tr>
                  <th scope="col" class="who">{{ t('polls.fields.recipients') }}</th>
                  <th v-for="s in poll.slots" :key="s.id" scope="col"><span class="d">{{ fmt.date(s.start) }}</span><span>{{ fmt.time(s.start) }}</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="i in poll.invitees" :key="i.id">
                  <th scope="row" class="who">{{ i.name }}</th>
                  <td v-for="s in poll.slots" :key="s.id">
                    <span v-if="cellOf(i, s)" class="ans"><BaseIcon :name="ANSWER_ICON[cellOf(i, s)!]" :size="14" />{{ t(`polls.answers.${cellOf(i, s)}`) }}</span>
                    <span v-else class="muted"><span aria-hidden="true">–</span><span class="sr-only">{{ t('polls.views.noAnswer') }}</span></span>
                  </td>
                </tr>
              </tbody>
              <tfoot>
                <tr>
                  <th scope="row" class="who">{{ t('polls.answers.yes') }}</th>
                  <td v-for="s in poll.slots" :key="s.id"><strong>{{ s.yes }}</strong></td>
                </tr>
              </tfoot>
            </table>
          </div>
        </template>
      </SlotViews>
    </section>

    <section class="stack" aria-labelledby="pd-who">
      <h2 id="pd-who">{{ t('polls.sections.who') }}</h2>
      <ul class="rows">
        <li v-for="i in poll.invitees" :key="i.id" class="row line">
          <div class="main">
            <strong>{{ i.name }}</strong>
            <span class="muted">{{ i.email }}</span>
            <span class="cluster">
              <ToneChip v-if="i.respondedAt" tone="success" icon="checkCircle" :label="t('polls.detail.answered')" />
              <ToneChip v-else-if="i.sentAt" tone="neutral" icon="hourglass" :label="t('polls.detail.waiting')" />
              <ToneChip v-else :tone="poll.status === 'draft' ? 'neutral' : 'danger'" :icon="poll.status === 'draft' ? 'draft' : 'alert'" :label="t(poll.status === 'draft' ? 'polls.detail.notYet' : 'polls.detail.notSent')" />
              <ToneChip v-if="i.reminderCount" tone="neutral" icon="send" :label="t('polls.remind.count', { n: i.reminderCount }, i.reminderCount)" />
              <ToneChip v-if="i.inOscar" tone="info" icon="link" :label="t('polls.detail.inOscar')" />
            </span>
            <span v-if="i.comment" class="muted">« {{ i.comment }} »</span>
          </div>
          <div v-if="poll.status === 'open'" class="cluster">
            <BaseButton icon="link" :label="t('polls.detail.copy', { who: i.name })" @click="copy(i)" />
            <BaseButton icon="send" :disabled="busy" :label="t('polls.detail.resend', { who: i.name })" @click="run(() => api.polls.resend(id, i.id), t('polls.sent'))" />
          </div>
        </li>
      </ul>
      <BaseCard v-if="poll.status === 'open'" class="stack">
        <div class="field">
          <label for="pd-add">{{ t('polls.detail.addPeople') }}</label>
          <RecipientInput id="pd-add" v-model="added" :label="t('polls.detail.addPeople')" />
        </div>
        <div><BaseButton icon="send" :disabled="busy || !added.length" :label="t('polls.sendTo', { n: added.length }, added.length)" @click="ask({ kind: 'add' })" /></div>
      </BaseCard>
    </section>
  </div>

  <BaseDialog :open="reminding === 'review'" :title="t('polls.remind.title')" @close="reminding = null">
    <TextareaField id="pr-note" v-model="note" :label="t('polls.remind.note')" :rows="3" />
    <p class="hint">{{ t('polls.remind.help') }}</p>
    <ul class="rows">
      <li v-for="i in remindable" :key="i.id" class="row remind">
        <CheckboxField :id="`pr-${i.id}`" :model-value="ticked.has(i.id)" :label="`${i.name} · ${i.email}`" @update:model-value="(v) => tick(i.id, v)" />
        <p class="preview"><strong>{{ t('polls.remind.subject', { title: poll?.title ?? '' }) }}</strong><br />{{ note }}<br /><span class="muted">{{ t('polls.remind.link') }}</span></p>
      </li>
    </ul>
    <template #footer>
      <BaseButton :label="t('common.back')" @click="reminding = null" />
      <BaseButton variant="primary" :disabled="!chosen.length" :label="t('polls.remind.send', { n: chosen.length }, chosen.length)" @click="reminding = 'confirm'" />
    </template>
  </BaseDialog>
  <BaseDialog :open="reminding === 'confirm'" :title="t('polls.remind.confirm')" @close="reminding = null">
    <ul :aria-label="t('polls.fields.recipients')"><li v-for="i in chosen" :key="i.id">{{ i.name }} · {{ i.email }}</li></ul>
    <template #footer>
      <BaseButton :label="t('common.back')" @click="reminding = 'review'" />
      <BaseButton variant="primary" icon="send" :disabled="busy" :label="t('common.send')" @click="remind" />
    </template>
  </BaseDialog>

  <BaseDialog :open="!!pending" :title="pending ? t(`polls.confirm.${pending.kind}.title`) : ''" @close="pending = null">
    <p v-if="pending?.kind === 'choose'"><strong>{{ when(pending.slot) }}</strong></p>
    <p v-if="pending">{{ t(`polls.confirm.${pending.kind}.text`) }}</p>
    <CheckboxField v-if="pending?.kind === 'choose' || pending?.kind === 'cancel'" v-model="notify" :label="t('polls.confirm.notify')" />
    <ul v-if="showRecipients" :aria-label="t('polls.fields.recipients')"><li v-for="r in recipientsOf" :key="r">{{ r }}</li></ul>
    <template #footer>
      <BaseButton :label="t('common.back')" @click="pending = null" />
      <BaseButton :variant="pending?.kind === 'cancel' || pending?.kind === 'delete' ? 'danger' : 'primary'" :disabled="busy" :label="t('common.validate')" @click="confirm" />
    </template>
  </BaseDialog>
</template>

<style scoped>
.detail { max-width: 1040px; }
.fields { display: flex; flex-wrap: wrap; gap: var(--space-3); align-items: end; }
.scroll { overflow: auto; max-height: min(65vh, 640px); border: var(--bw) solid var(--c-border); border-radius: var(--radius-md); background: var(--c-surface); }
.matrix { width: max-content; min-width: 100%; border-collapse: separate; border-spacing: 0; }
.matrix th, .matrix td { padding: var(--space-2) var(--space-3); border-bottom: 1px solid var(--c-border); text-align: center; white-space: nowrap; }
.matrix thead th { position: sticky; top: 0; z-index: 2; background: var(--c-surface-2); }
.matrix .d { display: block; font-size: var(--fs-sm); }
.matrix .who { position: sticky; left: 0; z-index: 1; background: var(--c-surface); text-align: left; }
.matrix thead .who { z-index: 3; background: var(--c-surface-2); }
.ans { display: inline-flex; align-items: center; gap: 4px; font-size: var(--fs-sm); }
.remind { display: grid; justify-items: start; gap: var(--space-1); }
.preview { font-size: var(--fs-sm); white-space: pre-line; }
.line { justify-content: space-between; flex-wrap: wrap; }
.main { flex: 1; display: grid; gap: 2px; min-width: 220px; }
</style>
