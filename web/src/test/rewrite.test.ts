import { flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { api } from '../api'
import { ApiError } from '../api/types'
import { splitWritten } from '../domain/rewrite'
import ComposeView from '../views/ComposeView.vue'
import { mountApp } from './helpers'

const SIGN = '-- \nDavid · IUT de Troyes'

describe('Reformuler son message avec Oscar (F-73)', () => {
  it('seul le texte écrit est pris : ni signature, ni citation, ni message transféré', () => {
    expect(splitWritten(`\nsalut claire\n\n${SIGN}`, [SIGN])).toEqual({ before: '\n', written: 'salut claire', after: `\n\n${SIGN}` })
    expect(splitWritten('ok pour moi\n\n> secret cité', []).written).toBe('ok pour moi')
    expect(splitWritten('voici\n\n---------- Message transféré ----------\nsecret', ['---------- Message transféré ----------']).written).toBe('voici')
    expect(splitWritten(`\n\n${SIGN}`, [SIGN]).written).toBe('')
  })

  async function write(text: string) {
    const { wrapper } = await mountApp(ComposeView, '/ecrire')
    await flushPromises()
    const area = wrapper.find('#body')
    const value = () => (area.element as HTMLTextAreaElement).value
    await area.setValue(`${text}${value()}`)
    const button = (label: string) => wrapper.findAll('button').find((b) => b.text() === label)
    const click = async (label: string) => { await button(label)!.trigger('click'); await flushPromises() }
    return { wrapper, value, click, button }
  }

  it('propose à côté, ne remplace que sur clic, garde la signature et s’annule', async () => {
    const { wrapper, value, click } = await write('salut claire. on se voit jeudi ?')
    const spy = vi.spyOn(api.mails, 'rewrite')
    const mine = value()
    await click('Reformuler avec Oscar')
    await click('Proposer une version')
    expect(spy.mock.calls[0]![0].text).toBe('salut claire. on se voit jeudi ?')
    expect(wrapper.text()).toContain('Salut claire. On se voit jeudi ?')
    expect(value()).toBe(mine)
    await click('Remplacer mon texte')
    expect(value()).toBe(mine.replace('salut claire. on', 'Salut claire. On'))
    await click('Revenir à mon texte')
    expect(value()).toBe(mine)
  })

  it('en cas d’échec, le dit et ne touche à rien', async () => {
    const { wrapper, value, click, button } = await write('salut claire')
    vi.spyOn(api.mails, 'rewrite').mockRejectedValue(new ApiError(409, 'Pour reformuler, il me faut un modèle de langage.'))
    const mine = value()
    await click('Reformuler avec Oscar')
    await click('Proposer une version')
    expect(wrapper.find('[role="alert"]').text()).toContain('modèle de langage')
    expect(button('Remplacer mon texte')).toBeUndefined()
    expect(value()).toBe(mine)
  })
})
