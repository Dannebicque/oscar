<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { api } from '../../api'
import { remotePollLink } from '../../domain/polls'
import { useInstanceStore } from '../../stores/instance'
import { useUiStore } from '../../stores/ui'
import BaseButton from '../ui/BaseButton.vue'
import Callout from '../ui/Callout.vue'

/** Un mail contient le lien d'un sondage d'une autre instance : proposer d'y répondre d'ici. Rien n'est contacté avant le clic. */
const props = defineProps<{ text: string }>()
const { t } = useI18n()
const router = useRouter()
const ui = useUiStore()
const instance = useInstanceStore()
const found = computed(() => (instance.info?.polls ? remotePollLink(props.text, location.origin) : null))
const busy = ref(false)
async function add() {
  busy.value = true
  try {
    await api.polls.addRemote(found.value!.link)
    await router.push('/sondages')
  } catch (e) {
    ui.notify(e instanceof Error && e.message ? e.message : t('common.actionFailed'), { tone: 'error' })
  } finally { busy.value = false }
}
</script>

<template>
  <Callout v-if="found" tone="info" icon="users">
    <p>{{ t('polls.mail.found', { host: found.host }) }}</p>
    <template #actions><BaseButton :disabled="busy" :label="t('polls.mail.answer')" @click="add" /></template>
  </Callout>
</template>
