import axe from 'axe-core'
import { flushPromises } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { api, resetApi } from '../api'
import { createMockApi } from '../api/mock'
import { nextEvent } from '../domain/agenda'
import { bestSlot, byDay, mergeSlots, remotePollLink } from '../domain/polls'
import type { PollInput } from '../domain/types'
import AnswerPollView from '../views/AnswerPollView.vue'
import PollDetailView from '../views/PollDetailView.vue'
import PollEditView from '../views/PollEditView.vue'
import PollsView from '../views/PollsView.vue'
import { addRecipient, mountApp } from './helpers'

const audit = async () => (await axe.run(document.body, { rules: { 'color-contrast': { enabled: false } }, runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] })).violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(' | ')}`)
const button = (text: string) => [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === text)!
const press = async (text: string) => { button(text).click(); await flushPromises() }

const input: PollInput = {
  title: 'Soutenances', description: '', location: '', message: '', mode: 'vote', visibility: 'hidden', calendarId: 'c', mailAccountId: 'm', deadline: null,
  slots: [{ start: '2030-01-07T09:00:00Z', end: '2030-01-07T09:15:00Z' }], invitees: [{ email: 'claire@x.fr', name: 'Claire' }],
}

describe('sondages (F-90 à F-95)', () => {
  afterEach(() => { document.body.innerHTML = ''; location.hash = ''; localStorage.clear() })

  it('fusionne sans doublon, groupe par jour et ne désigne un favori qu’avec un oui', () => {
    const a = { start: '2030-01-07T10:00:00Z', end: '2030-01-07T10:15:00Z' }
    expect(mergeSlots([a], [{ start: '2030-01-07T11:00:00+01:00', end: '2030-01-07T11:15:00+01:00' }])).toHaveLength(1)
    expect(byDay([a])).toHaveLength(1)
    const row = { ...a, id: 'x', yes: 0, maybe: 2, no: 0, bookedBy: null }
    expect(bestSlot([row])).toBeNull()
    expect(bestSlot([row, { ...row, id: 'y', yes: 1 }])).toBe('y')
  })

  it('F-91 : les créneaux proposés ne sont retenus qu’après validation, et l’envoi nomme les destinataires', async () => {
    const { wrapper } = await mountApp(PollEditView, '/')
    await wrapper.find('#pe-title').setValue('Entretiens')
    await wrapper.find('#pe-sentence').setValue('des créneaux de 15 minutes la semaine prochaine')
    await press('Proposer des créneaux')
    expect(document.body.textContent).toContain('Non précisé, j’ai supposé : les horaires.')
    expect(document.body.textContent).toContain('Suggestion')
    expect(document.body.textContent).not.toContain('Suggéré par l’IA')
    expect(document.body.textContent).toContain('Aucun créneau retenu')
    expect(await audit()).toEqual([])
    // Grille par défaut : un toucher écarte un créneau, la liste et le calendrier montrent les mêmes.
    const cell = () => document.body.querySelector<HTMLButtonElement>('table button.cell')!
    cell().click(); await flushPromises()
    expect(cell().getAttribute('aria-pressed')).toBe('false')
    expect(cell().textContent).toContain('Écarté')
    cell().click(); await flushPromises()
    await press('Calendrier')
    await vi.waitFor(() => expect(document.body.querySelector('.slot-cal .fc-event')).not.toBeNull())
    await press('Grille')
    await press('Valider ces 2 créneaux')
    expect(document.body.textContent).toContain('2 créneaux retenus')

    await addRecipient(wrapper, 'pe-to', 'claire@x.fr')
    await press('Envoyer à 1 personne')
    await wrapper.find('form.edit').trigger('submit')
    await flushPromises()
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain('claire@x.fr')
    expect(await api.polls.list()).toEqual([])
    await press('Envoyer')
    expect((await api.polls.list())[0].status).toBe('open')
  })

  it('F-95 : tableau de bord puis choix d’une date après confirmation', async () => {
    resetApi(createMockApi())
    const p = await api.polls.create(input)
    await api.polls.send(p.id)
    await mountApp(PollsView, '/', {}, { keepApi: true })
    expect(document.body.textContent).toContain('Soutenances')
    expect(document.body.textContent).toContain('Ouvert')
    expect(await audit()).toEqual([])

    document.body.innerHTML = ''
    await mountApp(PollDetailView, `/sondages/${p.id}`, {}, { keepApi: true })
    expect(document.body.textContent).toContain('claire@x.fr')
    expect(await audit()).toEqual([])
    document.body.querySelector<HTMLButtonElement>('table.grid button.cell')!.click() // la grille : toucher un créneau propose de le retenir
    await flushPromises()
    expect((await api.polls.get(p.id)).status).toBe('open') // rien avant la confirmation
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain('claire@x.fr')
    await press('Valider')
    expect((await api.polls.get(p.id)).status).toBe('closed')
  })

  it('F-92 : un créneau provisoire n’est pas le « prochain rendez-vous »', () => {
    const at = (h: number) => new Date(Date.UTC(2030, 0, 7, h)).toISOString()
    const base = { calendar: 'c', location: null, title: 't' }
    const out = nextEvent([{ ...base, id: 'p', start: at(9), end: at(10), provisional: true }, { ...base, id: 'r', start: at(11), end: at(12) }], [], new Date(at(8)), true)
    expect(out.next?.id).toBe('r')
  })

  it('F-97 : chaque relance se coche, puis une confirmation nomme les destinataires', async () => {
    resetApi(createMockApi())
    const p = await api.polls.create(input)
    await api.polls.send(p.id)
    await mountApp(PollDetailView, `/sondages/${p.id}`, {}, { keepApi: true })
    await press('Tableau')
    expect(document.body.querySelector('table.matrix')?.textContent).toContain('Claire')
    expect(await audit()).toEqual([])
    await press('Relire les relances')
    const send = () => [...document.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')].at(-1)!
    expect(send().disabled).toBe(true) // rien n'est coché d'avance
    document.querySelector<HTMLButtonElement>('[role="dialog"] [role="checkbox"]')!.click(); await flushPromises()
    await press('Envoyer 1 relance')
    expect((await api.polls.get(p.id)).invitees[0].reminderCount).toBe(0)
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain('claire@x.fr')
    // Le dernier bouton de la fenêtre de confirmation (la page en a un autre du même nom, désactivé).
    send().click(); await flushPromises()
    expect((await api.polls.get(p.id)).invitees[0].reminderCount).toBe(1)
  })

  it('F-99 : seul le lien d’un autre Oscar est reconnu', () => {
    const token = 'a'.repeat(64)
    expect(remotePollLink(`Voir https://oscar.univ.fr/repondre#t=${token} merci`, 'https://moi.fr')?.host).toBe('oscar.univ.fr')
    expect(remotePollLink(`https://moi.fr/repondre#t=${token}`, 'https://moi.fr')).toBeNull()
    expect(remotePollLink('https://x.fr/repondre#t=abc', 'https://moi.fr')).toBeNull()
  })

  it('F-94 : répondre sans compte, avec le jeton du fragment', async () => {
    location.hash = '#t=abc'
    await mountApp(AnswerPollView, '/', {}, { host: false })
    expect(document.body.textContent).toContain('Réunion de rentrée')
    expect(button('Envoyer ma réponse').disabled).toBe(true)
    expect(await audit()).toEqual([])
    await press('Oui')
    await press('Envoyer ma réponse')
    expect(document.body.textContent).toContain('Réponse enregistrée')
  })
})
