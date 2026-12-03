<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFormat } from '../../composables/useFormat'
import { byDay } from '../../domain/polls'
import type { PollAnswer, PollInviteeView, PollReply, PollViewSlot } from '../../domain/types'
import BaseButton from '../ui/BaseButton.vue'
import TextField from '../ui/TextField.vue'
import ToneChip from '../ui/ToneChip.vue'
import SlotViews, { type SlotItem } from './SlotViews.vue'

/** Répondre à un sondage : même formulaire pour le lien public et depuis son Oscar. Rien n'est enregistré avant le clic « Envoyer ». */
const props = defineProps<{ poll: PollInviteeView; busy?: boolean; idPrefix: string; level?: 2 | 4 }>()
const emit = defineEmits<{ respond: [reply: PollReply] }>()
const { t } = useI18n()
const fmt = useFormat()

const answers = ref<Record<string, PollAnswer>>({})
const slotId = ref<string | null>(null)
const comment = ref('')
watch(() => props.poll, (p) => {
  answers.value = { ...p.me.answers }
  slotId.value = p.mode === 'booking' ? (p.slots.find((s) => s.mine)?.id ?? null) : null
  comment.value = p.me.comment
}, { immediate: true })

const open = computed(() => props.poll.accepting)
/** Grille et calendrier : un toucher fait passer de Oui à Peut-être puis Non ; en réservation, il choisit le créneau. */
const items = computed<SlotItem[]>(() => props.poll.slots.map((s) => {
  const extra = s.conflict ? ` · ${t('polls.answer.busyShort')}` : ''
  const base = { key: s.id, start: s.start, end: s.end, readonly: !open.value || past(s) || !s.available }
  if (props.poll.mode === 'booking') {
    const on = slotId.value === s.id
    return { ...base, pressed: on, icon: !s.available ? 'lock' : on ? 'check' : 'plus', text: (!s.available ? t('polls.answer.taken') : on ? t('polls.answer.selected') : t('polls.answer.pick')) + extra }
  }
  const a = answers.value[s.id]
  return { ...base, pressed: a === 'yes' || a === 'maybe', icon: a ? CHOICES.find((c) => c.value === a)!.icon : 'plus', text: (a ? t(`polls.answers.${a}`) : t('polls.answer.unset')) + extra }
}))
function pick(id: string) {
  if (props.poll.mode === 'booking') { slotId.value = slotId.value === id ? null : id; return }
  const next: Record<string, PollAnswer> = { yes: 'maybe', maybe: 'no', no: 'yes' }
  answers.value = { ...answers.value, [id]: answers.value[id] ? next[answers.value[id]] : 'yes' }
}
const days = computed(() => byDay(props.poll.slots))
const past = (s: PollViewSlot) => Date.parse(s.start) <= Date.now()
const range = (s: PollViewSlot) => `${fmt.time(s.start)} – ${fmt.time(s.end)}`
const CHOICES: { value: PollAnswer; icon: string }[] = [{ value: 'yes', icon: 'check' }, { value: 'maybe', icon: 'hourglass' }, { value: 'no', icon: 'x' }]
/** En réservation, se désister est une réponse : on peut envoyer « aucun » si on avait un créneau. */
const canSend = computed(() => (props.poll.mode === 'booking' ? slotId.value !== null || props.poll.slots.some((s) => s.mine) : Object.keys(answers.value).length > 0))
function send() {
  emit('respond', props.poll.mode === 'booking' ? { slotId: slotId.value, comment: comment.value } : { answers: answers.value, comment: comment.value })
}
</script>

<template>
  <form class="stack" @submit.prevent="send">
    <p v-if="open" class="hint">{{ t(poll.mode === 'booking' ? 'polls.answer.bookingHelp' : 'polls.answer.voteHelp') }}</p>
    <SlotViews :items="items" :label="t('polls.sections.slots')" :memory="`answer-${poll.mode}`" :initial="poll.mode === 'vote' ? 'list' : 'grid'" @pick="pick">
      <template #list>
        <div class="stack">
          <section v-for="d in days" :key="d.day" class="stack">
            <component :is="`h${level ?? 2}`" class="day">{{ fmt.dateLong(d.day) }}</component>
            <ul class="rows">
              <li v-for="s in d.slots" :key="s.id" class="row slot" :class="{ hot: s.id === poll.chosenSlotId || s.mine, dim: !s.available || past(s) }">
                <div class="what">
                  <strong>{{ range(s) }}</strong>
                  <span class="cluster">
                    <ToneChip v-if="s.id === poll.chosenSlotId" tone="success" icon="checkCircle" :label="t('polls.answer.chosen')" />
                    <ToneChip v-if="s.conflict" tone="warn" icon="alert" :label="t('polls.answer.conflict')" />
                    <ToneChip v-if="!s.available" tone="neutral" icon="lock" :label="t('polls.answer.taken')" />
                    <span v-if="s.yes !== undefined && poll.mode === 'vote'" class="muted">{{ t('polls.counts', { yes: s.yes, maybe: s.maybe ?? 0, no: s.no ?? 0 }) }}</span>
                  </span>
                  <span v-if="s.others?.length" class="muted">{{ s.others.map((o) => `${o.name} (${t(`polls.answers.${o.answer}`)})`).join(', ') }}</span>
                </div>
                <div v-if="open && !past(s)" class="cluster" role="group" :aria-label="`${fmt.dateLong(d.day)}, ${range(s)}`">
                  <template v-if="poll.mode === 'vote'">
                    <BaseButton v-for="c in CHOICES" :key="c.value" :icon="c.icon" :label="t(`polls.answers.${c.value}`)" :pressed="answers[s.id] === c.value" @click="answers = { ...answers, [s.id]: c.value }" />
                  </template>
                  <BaseButton v-else-if="s.available" :icon="slotId === s.id ? 'check' : 'plus'" :label="t(slotId === s.id ? 'polls.answer.selected' : 'polls.answer.pick')" :pressed="slotId === s.id" @click="slotId = slotId === s.id ? null : s.id" />
                </div>
                <ToneChip v-else-if="poll.me.answers[s.id]" tone="neutral" icon="user" :label="t('polls.answer.yours', { answer: t(`polls.answers.${poll.me.answers[s.id]}`) })" />
              </li>
            </ul>
          </section>
        </div>
      </template>
    </SlotViews>
    <template v-if="open">
      <TextField :id="`${idPrefix}-comment`" v-model="comment" :label="t('polls.answer.comment')" />
      <slot />
      <div><BaseButton type="submit" variant="primary" icon="send" :disabled="busy || !canSend" :label="t(poll.me.respondedAt ? 'polls.answer.update' : 'polls.answer.submit')" /></div>
    </template>
  </form>
</template>

<style scoped>
.day { font-size: var(--fs-md); }
.day::first-letter { text-transform: uppercase; }
.slot { justify-content: space-between; flex-wrap: wrap; }
.what { display: grid; gap: 2px; }
</style>
