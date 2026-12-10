<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import OscarMark from '../OscarMark.vue'
import ToneChip from './ToneChip.vue'

/**
 * Tout ce qu'Oscar déduit, prépare ou propose est violet et porte cette pastille : son visage et « Oscar suggère ».
 * La mention « IA » seulement quand un modèle de langage a réellement produit le contenu (`ai`) : des règles de calcul ne sont pas de l'IA.
 * `short` : là où le visage et le nom d'Oscar sont déjà à côté, la pastille ne les répète pas.
 */
defineProps<{ ai?: boolean; short?: boolean }>()
const { t } = useI18n()
</script>

<template>
  <ToneChip tone="ai" :icon="ai ? 'sparkles' : 'bulb'" :label="t(short ? (ai ? 'common.aiBadge' : 'common.autoBadge') : (ai ? 'common.oscarAiBadge' : 'common.oscarBadge'))">
    <template v-if="!short" #icon><OscarMark width="16" height="16" /></template>
  </ToneChip>
</template>
