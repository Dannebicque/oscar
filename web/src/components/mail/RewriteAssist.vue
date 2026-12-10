<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, api } from '../../api'
import type { RewriteIntent } from '../../api/types'
import { splitWritten } from '../../domain/rewrite'
import BaseButton from '../ui/BaseButton.vue'
import SegmentedControl from '../ui/SegmentedControl.vue'
import SuggestBadge from '../ui/SuggestBadge.vue'

/**
 * Reformuler ce que l'utilisateur a écrit (F-73) : Oscar propose à côté, le texte ne change que sur « Remplacer », et le remplacement
 * s'annule. `marks` : là où s'arrête ce qu'il a écrit (signature, message transféré).
 */
const props = defineProps<{ modelValue: string; marks: string[]; identityId?: string; mailId?: string }>()
const emit = defineEmits<{ 'update:modelValue': [v: string] }>()
const { t } = useI18n()

const INTENTS: RewriteIntent[] = ['fix', 'clearer', 'shorter', 'warmer', 'formal']
const options = computed(() => INTENTS.map((v) => ({ value: v, label: t(`compose.rewrite.intent.${v}`) })))
const open = ref(false)
const intent = ref<RewriteIntent>('clearer')
const busy = ref(false)
const error = ref('')
/** La proposition, avec le message tel qu'il était quand elle a été demandée. */
const proposal = ref<{ source: string; next: string; text: string; ai: boolean; same: boolean } | null>(null)
const replaced = ref<{ from: string; to: string } | null>(null)
const written = computed(() => splitWritten(props.modelValue, props.marks).written)
const stale = computed(() => !!proposal.value && proposal.value.source !== props.modelValue)
const canUndo = computed(() => replaced.value?.to === props.modelValue)

async function propose() {
  const source = props.modelValue
  const parts = splitWritten(source, props.marks)
  proposal.value = null
  error.value = ''
  if (!parts.written) { error.value = t('compose.rewrite.empty'); return }
  busy.value = true
  try {
    const r = await api.mails.rewrite({ text: parts.written, intent: intent.value, identityId: props.identityId, mailId: props.mailId })
    proposal.value = { source, next: parts.before + r.text + parts.after, text: r.text, ai: r.ai, same: r.text.trim() === parts.written }
  } catch (e) {
    error.value = e instanceof ApiError && e.status > 0 && e.message ? e.message : t('compose.rewrite.failed')
  } finally { busy.value = false }
}
function accept() {
  const p = proposal.value
  if (!p || stale.value) return
  replaced.value = { from: p.source, to: p.next }
  proposal.value = null
  emit('update:modelValue', p.next)
}
function undo() {
  if (!replaced.value || !canUndo.value) return
  const { from } = replaced.value
  replaced.value = null
  emit('update:modelValue', from)
}
function close() {
  open.value = false
  proposal.value = null
  error.value = ''
}
</script>

<template>
  <div class="rewrite">
    <div class="bar">
      <BaseButton variant="ai" icon="bulb" :label="t('compose.rewrite.open')" :expanded="open" @click="open ? close() : (open = true)" />
      <BaseButton v-if="canUndo" variant="ghost" :label="t('compose.rewrite.undo')" @click="undo" />
    </div>
    <p v-if="canUndo" class="hint" role="status">{{ t('compose.rewrite.done') }}</p>

    <section v-if="open" class="callout panel-rewrite" data-tone="ai" :aria-label="t('compose.rewrite.open')">
      <div class="callout-body stack-sm">
        <SegmentedControl v-model="intent" :options="options" :label="t('compose.rewrite.intentLabel')" />
        <p class="hint">{{ t('compose.rewrite.scope') }}</p>
        <div class="bar">
          <BaseButton :label="t(proposal ? 'compose.rewrite.again' : 'compose.rewrite.propose')" :disabled="busy || !written" @click="propose" />
        </div>
        <p v-if="!written" class="hint">{{ t('compose.rewrite.empty') }}</p>
        <p v-if="busy" class="muted" role="status">{{ t('compose.rewrite.busy') }}</p>
        <p v-if="error" class="error-text" role="alert">{{ error }}</p>
        <div v-if="proposal" class="result stack-sm" aria-live="polite">
          <p class="who">{{ t('oscar.name') }} <SuggestBadge :ai="proposal.ai" short /></p>
          <p v-if="proposal.same">{{ t('compose.rewrite.same') }}</p>
          <template v-else>
            <p class="text">{{ proposal.text }}</p>
            <p v-if="stale" class="muted" role="status">{{ t('compose.rewrite.stale') }}</p>
            <div class="bar">
              <BaseButton variant="primary" :label="t('compose.rewrite.accept')" :disabled="stale" @click="accept" />
              <BaseButton :label="t('compose.rewrite.keep')" @click="proposal = null" />
            </div>
          </template>
        </div>
      </div>
    </section>
  </div>
</template>

<style scoped>
.rewrite, .stack-sm { display: grid; gap: var(--space-2); min-width: 0; }
.bar { display: flex; gap: var(--space-2); flex-wrap: wrap; align-items: center; }
.panel-rewrite { color: var(--c-text); }
.who { display: flex; gap: var(--space-2); align-items: center; font-weight: 800; color: var(--c-ai); }
.text { white-space: pre-wrap; overflow-wrap: anywhere; padding: var(--space-3); border-radius: var(--radius-md); background: var(--c-surface); border: var(--bw) solid var(--c-ai); }
</style>
