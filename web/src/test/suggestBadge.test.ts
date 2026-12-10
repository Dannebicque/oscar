import { describe, expect, it } from 'vitest'
import SuggestBadge from '../components/ui/SuggestBadge.vue'
import { mountApp } from './helpers'

describe('pastille des propositions d’Oscar', () => {
  it('violette dans tous les cas, « IA » seulement quand un modèle a répondu', async () => {
    const rules = (await mountApp(SuggestBadge, '/', {})).wrapper
    expect(rules.text()).toBe('Oscar suggère')
    const model = (await mountApp(SuggestBadge, '/', { ai: true })).wrapper
    expect(model.text()).toBe('Oscar suggère avec l’IA')
    // Là où Oscar est déjà nommé, la pastille ne répète ni son nom ni son visage.
    expect((await mountApp(SuggestBadge, '/', { short: true })).wrapper.text()).toBe('Suggestion')
    expect(rules.html()).toContain('data-tone="ai"')
    expect(model.html()).toContain('data-tone="ai"')
  })
})
