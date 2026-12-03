<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { api } from '../api'
import PollAnswerForm from '../components/polls/PollAnswerForm.vue'
import BaseButton from '../components/ui/BaseButton.vue'
import BaseCard from '../components/ui/BaseCard.vue'
import EmptyState from '../components/ui/EmptyState.vue'
import ErrorState from '../components/ui/ErrorState.vue'
import PageHeader from '../components/ui/PageHeader.vue'
import SelectField from '../components/ui/SelectField.vue'
import TextField from '../components/ui/TextField.vue'
import ToneChip from '../components/ui/ToneChip.vue'
import { useFormat } from '../composables/useFormat'
import { STATUS_CHIP } from '../domain/polls'
import type { Poll, PollInvitation, PollReply, RemotePoll } from '../domain/types'
import { useAccountsStore } from '../stores/accounts'
import { useUiStore } from '../stores/ui'

/** Tableau de bord des sondages (F-95) : les miens, et ceux reçus d'autres personnes de la même instance. */
const { t } = useI18n()
const router = useRouter()
const fmt = useFormat()
const ui = useUiStore()
const accounts = useAccountsStore()

const polls = ref<Poll[]>([])
/** Reçus : de la même instance, et d'autres instances (avec `host`). */
type Received = PollInvitation & Partial<Pick<RemotePoll, 'host' | 'gone'>>
const received = ref<Received[]>([])
const link = ref('')
const loading = ref(true)
const failed = ref(false)
const busy = ref(false)
const answering = ref<string | null>(null)
/** Agenda où pré-réserver, par sondage reçu ; vide = nulle part. */
const holdIn = ref<Record<string, string>>({})

async function load() {
  loading.value = true
  failed.value = false
  try {
    const [mine, local, remote] = await Promise.all([api.polls.list(), api.polls.invitations(), api.polls.remote()])
    polls.value = mine
    received.value = [...local, ...remote]
    if (!accounts.loaded) await accounts.load()
    const first = accounts.calendar.find((c) => !c.personal)?.id ?? ''
    for (const i of received.value) holdIn.value[i.id] = i.holdCalendarId ?? (i.me.respondedAt ? '' : first)
  } catch { failed.value = true } finally { loading.value = false }
}
onMounted(load)

const answered = (p: Poll) => p.invitees.filter((i) => i.respondedAt).length
const calendarOptions = computed(() => [{ value: '', label: t('polls.received.noHold') }, ...accounts.calendar.map((c) => ({ value: c.id, label: c.label }))])

async function respond(i: Received, reply: PollReply) {
  busy.value = true
  try {
    const next = await (i.host ? api.polls.answerRemote : api.polls.answerInvitation)(i.id, reply, holdIn.value[i.id] || null)
    received.value = received.value.map((x) => (x.id === i.id ? next : x))
    answering.value = null
    ui.notify(t('polls.answer.saved'))
  } catch (e) {
    ui.notify(e instanceof Error && e.message ? e.message : t('common.actionFailed'), { tone: 'error' })
  } finally { busy.value = false }
}

const fail = (e: unknown) => ui.notify(e instanceof Error && e.message ? e.message : t('common.actionFailed'), { tone: 'error' })
async function run(action: () => Promise<void>) {
  busy.value = true
  try { await action() } catch (e) { fail(e) } finally { busy.value = false }
}
const addRemote = () => run(async () => {
  const added = await api.polls.addRemote(link.value.trim())
  link.value = ''
  holdIn.value[added.id] = accounts.calendar.find((c) => !c.personal)?.id ?? ''
  received.value = [added, ...received.value.filter((x) => x.id !== added.id)]
  answering.value = added.id
})
const refresh = (i: Received) => run(async () => {
  const next = await api.polls.refreshRemote(i.id)
  received.value = received.value.map((x) => (x.id === i.id ? next : x))
  ui.notify(t('polls.received.refreshed'))
})
const forget = (i: Received) => run(async () => {
  await api.polls.forgetRemote(i.id)
  received.value = received.value.filter((x) => x.id !== i.id)
  ui.notify(t('polls.received.forgotten'))
})
</script>

<template>
  <PageHeader :title="t('polls.title')" :subtitle="t('polls.subtitle')">
    <BaseButton variant="primary" icon="plus" :label="t('polls.new')" @click="router.push('/sondages/nouveau')" />
  </PageHeader>

  <p v-if="loading" class="muted" role="status">{{ t('common.loading') }}</p>
  <ErrorState v-else-if="failed" @retry="load" />
  <div v-else class="stack">
    <section class="stack" aria-labelledby="pl-mine">
      <h2 id="pl-mine">{{ t('polls.mine') }}</h2>
      <EmptyState v-if="!polls.length" icon="calendar" :text="t('polls.empty')" />
      <ul v-else class="rows">
        <li v-for="p in polls" :key="p.id" class="row line" :class="{ dim: p.status === 'cancelled' }">
          <div class="main">
            <strong>{{ p.title }}</strong>
            <span class="cluster">
              <ToneChip :tone="STATUS_CHIP[p.status].tone" :icon="STATUS_CHIP[p.status].icon" :label="t(`polls.status.${p.status}`)" />
              <ToneChip tone="neutral" :icon="p.mode === 'booking' ? 'user' : 'users'" :label="t(`polls.modes.${p.mode}`)" />
              <span class="muted">{{ t('polls.summary', { done: answered(p), total: p.invitees.length, slots: p.slots.length }) }}</span>
              <span v-if="p.chosenSlotId" class="muted">{{ fmt.dateTime(p.slots.find((s) => s.id === p.chosenSlotId)?.start ?? p.createdAt) }}</span>
            </span>
          </div>
          <BaseButton :label="t('common.open')" @click="router.push(`/sondages/${p.id}`)" />
        </li>
      </ul>
    </section>

    <section class="stack" aria-labelledby="pl-in">
      <h2 id="pl-in">{{ t('polls.received.title') }}</h2>
      <BaseCard v-for="i in received" :key="i.id" class="stack">
        <h3>{{ i.title }}</h3>
        <p class="cluster">
          <span class="muted">{{ t('polls.received.from', { who: i.organizer }) }}</span>
          <ToneChip v-if="i.host" tone="neutral" icon="link" :label="i.host" />
          <ToneChip v-if="i.gone" tone="warn" icon="alert" :label="t('polls.received.gone')" />
          <ToneChip :tone="i.me.respondedAt ? 'success' : 'warn'" :icon="i.me.respondedAt ? 'checkCircle' : 'hourglass'" :label="t(i.me.respondedAt ? 'polls.received.answered' : 'polls.received.waiting')" />
          <ToneChip v-if="i.status !== 'open'" :tone="STATUS_CHIP[i.status].tone" :icon="STATUS_CHIP[i.status].icon" :label="t(`polls.status.${i.status}`)" />
        </p>
        <div class="cluster">
          <BaseButton :expanded="answering === i.id" :label="t(i.accepting ? 'polls.received.reply' : 'polls.received.see')" @click="answering = answering === i.id ? null : i.id" />
          <template v-if="i.host">
            <BaseButton icon="refresh" :disabled="busy" :label="t('polls.received.refresh')" @click="refresh(i)" />
            <BaseButton icon="x" :disabled="busy" :label="t('polls.received.forget')" @click="forget(i)" />
          </template>
        </div>
        <PollAnswerForm v-if="answering === i.id" :poll="i" :busy="busy" :level="4" :id-prefix="`in-${i.id}`" @respond="(r) => respond(i, r)">
          <SelectField :id="`hold-${i.id}`" v-model="holdIn[i.id]" :label="t('polls.received.holdIn')" :options="calendarOptions" :hint="t('polls.received.holdHint')" />
        </PollAnswerForm>
      </BaseCard>
      <form class="cluster remote" @submit.prevent="addRemote">
        <TextField id="pl-link" v-model="link" type="url" :label="t('polls.received.link')" :hint="t('polls.received.linkHint')" />
        <BaseButton type="submit" icon="plus" :disabled="busy || !link.trim()" :label="t('common.add')" />
      </form>
    </section>
  </div>
</template>

<style scoped>
.line { justify-content: space-between; flex-wrap: wrap; }
.main { flex: 1; display: grid; gap: var(--space-1); min-width: 200px; }
.remote { align-items: end; }
.remote > :first-child { flex: 1; min-width: 220px; }
</style>
