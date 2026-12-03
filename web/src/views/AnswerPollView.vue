<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, api } from '../api'
import { useFormat } from '../composables/useFormat'
import PollAnswerForm from '../components/polls/PollAnswerForm.vue'
import BaseButton from '../components/ui/BaseButton.vue'
import Callout from '../components/ui/Callout.vue'
import ToneChip from '../components/ui/ToneChip.vue'
import OscarMark from '../components/OscarMark.vue'
import type { PollInviteeView, PollReply } from '../domain/types'

/** Répondre sans compte (F-94). Le jeton vient du fragment du lien (jamais envoyé dans une adresse de requête) ; il y reste pour revenir. */
const { t } = useI18n()
const fmt = useFormat()
const token = new URLSearchParams(location.hash.slice(1)).get('t') ?? ''
const poll = ref<PollInviteeView | null>(null)
const error = ref('')
const loading = ref(true)
const busy = ref(false)
const saved = ref(false)
const message = (e: unknown) => (e instanceof ApiError && e.status !== 0 ? e.message : t('polls.answer.unreachable'))

async function load() {
  loading.value = true
  error.value = ''
  try { poll.value = await api.polls.publicView(token) } catch (e) { error.value = message(e) } finally { loading.value = false }
}
onMounted(load)

async function respond(reply: PollReply) {
  busy.value = true
  saved.value = false
  error.value = ''
  try {
    poll.value = await api.polls.publicRespond(token, reply)
    saved.value = true
  } catch (e) {
    const text = message(e)
    // Créneau pris entre-temps ou sondage clos : on relit pour montrer l'état à jour.
    if (e instanceof ApiError && e.status === 409) await load()
    error.value = text
  } finally { busy.value = false }
}

function downloadIcs() {
  const url = URL.createObjectURL(new Blob([poll.value?.ics ?? ''], { type: 'text/calendar' }))
  const a = document.createElement('a')
  a.href = url
  a.download = 'rendez-vous.ics'
  a.click()
  URL.revokeObjectURL(url)
}
</script>

<template>
  <main id="main" class="wrap stack">
    <p class="mark"><span class="logo"><OscarMark /></span><strong>oscar</strong></p>
    <h1>{{ poll?.title ?? t('polls.answer.title') }}</h1>
    <p v-if="loading" class="muted" role="status">{{ t('common.loading') }}</p>
    <Callout v-if="error && !poll" tone="danger" icon="alert" :level="2" role="alert"><p>{{ error }}</p></Callout>
    <template v-if="poll">
      <p class="muted">{{ t('polls.answer.from', { who: poll.organizer, name: poll.me.name }) }}</p>
      <p v-if="poll.status === 'open' && poll.deadline"><ToneChip :tone="poll.accepting ? 'info' : 'warn'" :icon="poll.accepting ? 'clock' : 'lock'" :label="t(poll.accepting ? 'polls.deadline.before' : 'polls.deadline.passed', { date: fmt.dateTime(poll.deadline) })" /></p>
      <p v-if="poll.location"><strong>{{ t('polls.fields.location') }}</strong> : {{ poll.location }}</p>
      <p v-if="poll.description" class="desc">{{ poll.description }}</p>
      <p v-if="poll.status !== 'open'"><ToneChip :tone="poll.status === 'cancelled' ? 'warn' : 'success'" :icon="poll.status === 'cancelled' ? 'x' : 'checkCircle'" :label="t(`polls.answer.ended.${poll.status}`)" /></p>
      <div v-if="poll.ics"><BaseButton icon="download" :label="t('polls.answer.ics')" @click="downloadIcs" /></div>
      <PollAnswerForm :poll="poll" :busy="busy" id-prefix="public" @respond="respond" />
      <Callout v-if="error" tone="danger" icon="alert" :level="2" role="alert"><p>{{ error }}</p></Callout>
      <Callout v-if="saved" tone="success" icon="checkCircle" :level="2" role="status"><p>{{ t('polls.answer.saved') }}</p></Callout>
      <p class="hint">{{ t('polls.answer.timezone') }}</p>
    </template>
  </main>
</template>

<style scoped>
.wrap { width: min(900px, 100%); margin: 0 auto; padding: var(--space-5) var(--space-4); }
.mark { display: flex; align-items: center; gap: var(--space-2); }
.logo { width: 36px; height: 36px; border-radius: var(--radius-md); background: var(--c-primary); color: var(--c-on-primary); display: inline-flex; align-items: center; justify-content: center; }
.desc { white-space: pre-line; }
</style>
