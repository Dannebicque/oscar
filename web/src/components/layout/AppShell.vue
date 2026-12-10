<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, watch, watchEffect } from 'vue'
import { DropdownMenuContent, DropdownMenuItem, DropdownMenuPortal, DropdownMenuRoot, DropdownMenuTrigger } from 'reka-ui'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { useAccountsStore } from '../../stores/accounts'
import { useAuthStore } from '../../stores/auth'
import { useInstanceStore } from '../../stores/instance'
import { useSettingsStore } from '../../stores/settings'
import { useSwipeNav } from '../../composables/useSwipeNav'
import { useShortcuts } from '../../composables/useShortcuts'
import { useSystemStore } from '../../stores/system'
import DemoBanner from './DemoBanner.vue'
import OfflineBanner from './OfflineBanner.vue'
import UndoSendBar from './UndoSendBar.vue'
import QuickCaptureDialog from './QuickCaptureDialog.vue'
import { onNative } from '../../desktop/bridge'
import { useDesktopNotifications } from '../../desktop/useDesktopNotifications'
import { useUiStore } from '../../stores/ui'
import ShortcutsDialog from './ShortcutsDialog.vue'
import BaseIcon from '../ui/BaseIcon.vue'
import ToastHost from '../ui/ToastHost.vue'
import OscarMark from '../OscarMark.vue'
import { session } from '../../api'
import { MAIN_NAV } from './NavLinks'
import StatusBar from './StatusBar.vue'

const { t } = useI18n()
const route = useRoute()
const instance = useInstanceStore()
const system = useSystemStore()
const auth = useAuthStore()
const settings = useSettingsStore()
const accounts = useAccountsStore()
const router = useRouter()
useShortcuts()
useSwipeNav()
useDesktopNotifications()
const ui = useUiStore()
/** Bureau : le raccourci global et le menu de la barre système ouvrent la capture rapide. */
let offCapture: (() => void) | undefined
onMounted(async () => { offCapture = await onNative('oscar://quick-capture', () => { ui.quickCaptureOpen = true }) })
onBeforeUnmount(() => offCapture?.())

/** Charge les données de la session, puis les rafraîchit chaque minute (le temps réel viendra avec Mercure). */
let poll: ReturnType<typeof setInterval> | undefined
async function start() {
  if (!auth.authenticated) return
  await settings.loadFromServer()
  await Promise.all([system.load(), accounts.load()])
  clearInterval(poll)
  poll = setInterval(() => { if (document.visibilityState === 'visible') void system.load() }, 60_000)
}
onMounted(start)
onBeforeUnmount(() => clearInterval(poll))
watch(() => auth.authenticated, (ok) => { if (ok) void start(); else { clearInterval(poll); router.replace({ name: 'login' }) } })
async function signOut() {
  await auth.logout()
  router.replace({ name: 'login' })
}

const isDemo = import.meta.env.VITE_DEMO === 'true'

/** Menu flottant : les rubriques secondaires se rangent sous « Plus ». */
const dock = computed(() => settings.s.menu === 'dock')
/** Les notifications, hors de la coquille, ont besoin de savoir qu'il faut passer au-dessus du menu. */
watchEffect(() => { document.documentElement.dataset.menu = settings.s.menu })
const more = computed(() => [
  ...(instance.info?.polls ? [{ to: '/sondages', icon: 'users', label: 'nav.polls', on: isPolls.value }] : []),
  { to: '/reglages', icon: 'settings', label: 'nav.settings', on: route.name === 'settings' || route.name === 'journal' },
  ...(session.admin ? [{ to: '/administration', icon: 'lock', label: 'nav.admin', on: route.name === 'admin' }] : []),
])

const isPolls = computed(() => String(route.meta.title ?? '').startsWith('polls.'))

/** aria-current sur la rubrique active, y compris pour les sous-routes (/mails/:id). */
const isCurrent = (name: string) => route.name === name || (name === 'mails' && route.name === 'compose')
</script>

<template>
  <a class="skip" href="#main">{{ t('app.skip') }}</a>
  <a class="skip" href="#nav">{{ t('app.skipNav') }}</a>
  <DemoBanner v-if="isDemo" />
  <div class="shell" :class="{ dock }">
    <header class="topbar">
      <RouterLink to="/" class="brand" :aria-label="t('app.name')"><span class="logo"><OscarMark /></span><span class="word">oscar</span></RouterLink>
      <div class="top-actions">
        <RouterLink to="/alertes" class="icon-link" :aria-label="t('nav.alertsCount', { n: system.unreadCount }, system.unreadCount)">
          <BaseIcon name="bell" /><span v-if="system.unreadCount" class="badge" aria-hidden="true">{{ system.unreadCount }}</span>
        </RouterLink>
        <RouterLink to="/reglages" class="icon-link" :aria-label="t('nav.settings')"><BaseIcon name="settings" /></RouterLink>
      </div>
    </header>

    <nav id="nav" class="nav" :aria-label="t('nav.label')" tabindex="-1">
      <RouterLink to="/" class="brand rail-brand" :aria-label="t('app.name')"><span class="logo"><OscarMark /></span></RouterLink>
      <RouterLink
        v-for="n in MAIN_NAV" :key="n.name" :to="n.to" class="link" :class="{ center: n.name === 'suivis', current: isCurrent(n.name) }"
        :aria-current="isCurrent(n.name) ? 'page' : undefined"
      >
        <span v-if="n.name === 'suivis'" class="orb" aria-hidden="true"><BaseIcon :name="n.icon" :size="20" /></span><BaseIcon v-else :name="n.icon" :size="22" /><span>{{ t(n.label) }}</span>
      </RouterLink>
      <RouterLink v-if="!dock && instance.info?.polls" to="/sondages" class="link wide" :class="{ current: isPolls }" :aria-current="isPolls ? 'page' : undefined">
        <BaseIcon name="users" :size="22" /><span>{{ t('nav.polls') }}</span>
      </RouterLink>
      <RouterLink to="/alertes" class="link wide spacer" :class="{ current: route.name === 'alerts' }" :aria-current="route.name === 'alerts' ? 'page' : undefined" :aria-label="t('nav.alertsCount', { n: system.unreadCount }, system.unreadCount)">
        <BaseIcon name="bell" :size="22" /><span>{{ t('nav.alerts') }}</span><span v-if="system.unreadCount" class="badge" aria-hidden="true">{{ system.unreadCount }}</span>
      </RouterLink>
      <RouterLink v-if="!dock" to="/reglages" class="link wide" :class="{ current: route.name === 'settings' || route.name === 'journal' }" :aria-current="route.name === 'settings' ? 'page' : undefined">
        <BaseIcon name="settings" :size="22" /><span>{{ t('nav.settings') }}</span>
      </RouterLink>
      <RouterLink v-if="!dock && session.admin" to="/administration" class="link wide" :class="{ current: route.name === 'admin' }" :aria-current="route.name === 'admin' ? 'page' : undefined">
        <BaseIcon name="lock" :size="22" /><span>{{ t('nav.admin') }}</span>
      </RouterLink>
      <button v-if="!dock && session.token" type="button" class="link wide out" :aria-label="t('nav.signOut')" @click="signOut"><BaseIcon name="lock" :size="22" /><span>{{ t('nav.signOutShort') }}</span></button>
      <DropdownMenuRoot v-if="dock" :modal="false">
        <DropdownMenuTrigger type="button" class="link wide out" :class="{ current: more.some((m) => m.on) }">
          <BaseIcon name="more" :size="22" /><span>{{ t('nav.more') }}</span>
        </DropdownMenuTrigger>
        <DropdownMenuPortal>
          <DropdownMenuContent class="navmenu" side="top" align="end" :side-offset="12">
            <DropdownMenuItem v-for="m in more" :key="m.to" as-child>
              <RouterLink :to="m.to" class="navmenu-item" :aria-current="m.on ? 'page' : undefined"><BaseIcon :name="m.icon" />{{ t(m.label) }}</RouterLink>
            </DropdownMenuItem>
            <DropdownMenuItem v-if="session.token" class="navmenu-item" @select="signOut"><BaseIcon name="lock" />{{ t('nav.signOut') }}</DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenuPortal>
      </DropdownMenuRoot>
    </nav>

    <main id="main" tabindex="-1" :class="{ bleed: route.meta.bleed }"><UndoSendBar />
    <OfflineBanner class="ob" /><div class="page"><RouterView /></div></main>
    <StatusBar />
  </div>
  <ShortcutsDialog />
  <QuickCaptureDialog />
  <ToastHost />
</template>

<style scoped>
.skip { position: absolute; left: var(--space-2); top: -80px; z-index: 100; background: var(--c-surface); color: var(--c-text); border: 2px solid var(--c-focus); padding: var(--space-3) var(--space-4); border-radius: var(--radius-sm); }
.skip:focus { top: var(--space-2); }
.skip + .skip:focus { left: 200px; }

/* L'application occupe la fenêtre : la zone centrale défile, la barre d'état reste visible (standard des clients de messagerie). */
.shell { display: grid; grid-template-columns: var(--rail-w) minmax(0, 1fr); grid-template-rows: minmax(0, 1fr) auto; grid-template-areas: 'nav main' 'status status'; height: 100dvh; }
.topbar { display: none; }
.nav { grid-area: nav; min-height: 0; overflow-y: auto; overflow-x: hidden; display: flex; flex-direction: column; gap: var(--space-1); padding: var(--space-3) var(--space-2); background: var(--c-surface); border-right: var(--bw) solid var(--c-border); }
main { grid-area: main; padding: var(--space-5) var(--space-5); min-width: 0; min-height: 0; overflow-y: auto; scroll-padding-top: var(--space-5); }
.page { width: 100%; }
.ob { margin: calc(var(--space-5) * -1) calc(var(--space-5) * -1) var(--space-4); }
main.bleed .ob { margin: 0; }
main.bleed { padding: 0; overflow: hidden; }
main.bleed .page { max-width: none; height: 100%; margin: 0; }
.brand { display: flex; align-items: center; gap: var(--space-2); text-decoration: none; color: var(--c-text); font-weight: 800; }
.rail-brand { justify-content: center; margin-bottom: var(--space-3); }
.logo { width: 38px; height: 38px; border-radius: var(--radius-md); background: var(--c-primary); display: inline-flex; align-items: center; justify-content: center; color: var(--c-on-primary); box-shadow: var(--glow); }
.link { box-sizing: border-box; width: 100%; min-width: 0; padding: var(--space-1) 2px; position: relative; min-height: 62px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px; text-align: center; font-size: 0.75rem; color: var(--c-text-muted); text-decoration: none; border-radius: var(--radius-md); font-weight: 600; border: var(--bw) solid transparent; }
.link:hover { background: var(--c-surface-2); }
.link.current { background: var(--c-primary-soft); color: var(--c-on-primary-soft); font-weight: 800; border-color: color-mix(in srgb, var(--c-accent) 40%, transparent); }
.orb { display: inline-flex; align-items: center; justify-content: center; }
/* Suivis, le cœur d'Oscar : un pavé plein, plus haut que les autres. Rubrique active : double filet et nom souligné. */
.link.center { min-height: 84px; margin-block: var(--space-2); gap: var(--space-1); font-size: 0.8125rem; font-weight: 800; background: var(--c-primary); color: var(--c-on-primary); border-color: var(--c-primary); border-radius: var(--radius-lg); box-shadow: 0 8px 18px -8px color-mix(in srgb, var(--c-primary) 70%, transparent), var(--glow); }
.link.center:hover { background: var(--c-primary-hover); }
.link.center.current { box-shadow: 0 0 0 2px var(--c-surface), 0 0 0 4px var(--c-primary); }
.link.center.current > span:not(.orb) { text-decoration: underline; text-underline-offset: 4px; text-decoration-thickness: 2px; }
.link > span:not(.orb):not(.badge) { max-width: 100%; text-align: center; line-height: 1.15; overflow-wrap: anywhere; hyphens: auto; }
.link > :deep(svg), .link > .orb { flex: none; }
.spacer { margin-top: auto; }
:root[data-style='neon'][data-theme='dark'] .link.current { box-shadow: var(--glow-soft); text-shadow: var(--text-glow); }
.out { border: 0; background: transparent; padding-inline: 2px; font: inherit; font-size: 0.75rem; cursor: pointer; }
.badge { position: absolute; top: 6px; right: 14px; min-width: 20px; height: 20px; padding: 0 5px; border-radius: 10px; background: var(--c-danger-solid); color: var(--c-on-danger-solid); font-size: 0.75rem; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; }
:root[data-theme='contrast'] .badge { background: var(--c-text); color: var(--c-bg); }

@media (max-width: 720px) {
  /* La barre du bas et la barre d'état restent visibles : seule la zone centrale défile (U-01). */
  .shell { grid-template-columns: minmax(0, 1fr); grid-template-rows: auto minmax(0, 1fr) auto auto; grid-template-areas: 'top' 'main' 'nav' 'status'; }
  .topbar { grid-area: top; display: flex; align-items: center; justify-content: space-between; padding: var(--space-2) var(--space-4); background: var(--c-surface); border-bottom: 1px solid var(--c-border); }
  .top-actions { display: flex; gap: var(--space-1); }
  .icon-link { position: relative; width: var(--target); height: var(--target); display: inline-flex; align-items: center; justify-content: center; color: var(--c-text); border-radius: var(--radius-sm); }
  .icon-link .badge { top: 2px; right: 0; }
  .word { font-size: var(--fs-lg); }
  .nav { position: relative; z-index: 6; overflow: visible; height: auto; flex-direction: row; justify-content: space-around; padding: var(--space-1) var(--space-2); border-right: 0; border-top: 1px solid var(--c-border); }
  .rail-brand, .wide { display: none; }
  .link { flex: 1; min-height: var(--target); }
  .link.current:not(.center) { box-shadow: inset 0 -4px 0 var(--c-primary); }
  .link.center { min-height: 60px; margin: -18px var(--space-1) 0; }
  main { padding: var(--space-4); }
  main.bleed { padding: 0; }
}
@media (min-width: 721px) { .word { display: none; } .topbar { display: none; } }

/* Menu flottant : posé sur le bas de la zone centrale, qui garde la place de défiler jusqu'au bout. */
.shell.dock { grid-template-columns: minmax(0, 1fr); grid-template-rows: minmax(0, 1fr) auto; grid-template-areas: 'main' 'status'; }
.dock .nav { grid-area: main; align-self: end; justify-self: center; z-index: 6; position: relative; flex-direction: row; align-items: center; justify-content: center; gap: var(--space-1); overflow: visible; max-width: calc(100% - var(--space-4)); margin-bottom: var(--space-3); padding: 6px var(--space-3); background: color-mix(in srgb, var(--c-surface) 94%, transparent); backdrop-filter: blur(14px); border: 1px solid var(--c-border-strong); border-radius: 999px; box-shadow: var(--shadow-2); }
.dock .rail-brand { display: none; }
.dock .link { width: 76px; min-height: 54px; border-radius: 999px; }
.dock .spacer { margin-top: 0; margin-left: var(--space-2); }
.dock .badge { top: 2px; right: 14px; }
.dock .link.center { flex: none; width: 84px; height: 84px; margin: -34px var(--space-2) 0; border-radius: 50%; border: 4px solid var(--c-surface); box-shadow: var(--shadow-2), var(--glow); }
.dock .link.center.current { box-shadow: 0 0 0 3px var(--c-primary), var(--shadow-2); }
.dock main { padding-bottom: 120px; scroll-padding-bottom: 120px; }
.dock main.bleed { padding-bottom: 92px; }
@media (max-width: 720px) {
  .shell.dock { grid-template-rows: auto minmax(0, 1fr) auto; grid-template-areas: 'top' 'main' 'status'; }
  .dock .nav { width: calc(100% - var(--space-4)); margin-bottom: var(--space-2); padding: 4px var(--space-2); gap: 0; }
  .dock .wide { display: none; }
  .dock .link { flex: 1; width: auto; min-width: 0; min-height: var(--target); }
  .dock .link.center { flex: none; width: 74px; height: 74px; margin: -28px var(--space-1) 0; }
  .dock .link.current:not(.center) { box-shadow: none; }
  .dock main { padding-bottom: 104px; scroll-padding-bottom: 104px; }
  .dock main.bleed { padding-bottom: 80px; }
}
</style>
<style>
/* Hors portée : le menu « Plus » est rendu à la racine du document. */
.navmenu { z-index: 60; display: grid; gap: 2px; min-width: 220px; padding: var(--space-2); background: var(--c-surface); border: 1px solid var(--c-border-strong); border-radius: var(--radius-lg); box-shadow: var(--shadow-2); }
.navmenu-item { display: flex; align-items: center; gap: var(--space-3); min-height: var(--target); padding: 0 var(--space-3); border-radius: var(--radius-sm); color: var(--c-text); text-decoration: none; cursor: pointer; }
.navmenu-item[data-highlighted] { background: var(--c-surface-2); outline: 2px solid var(--c-focus); outline-offset: -2px; }
.navmenu-item[aria-current='page'] { font-weight: 800; background: var(--c-primary-soft); color: var(--c-on-primary-soft); }
</style>
