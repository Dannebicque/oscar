import type { PollSlotRow, PollStatus, TimeSlot } from './types'

/** Le premier lien de sondage d'un AUTRE Oscar dans un texte. */
export function remotePollLink(text: string, ownOrigin: string): { link: string; host: string } | null {
  for (const m of text.matchAll(/(https?:\/\/([a-z0-9.-]+(?::\d{1,5})?))\/repondre#t=[0-9a-f]{64}/gi)) {
    if (m[1].toLowerCase() !== ownOrigin.toLowerCase()) return { link: m[0], host: m[2] }
  }
  return null
}

export const slotKey = (s: TimeSlot) => `${Date.parse(s.start)}-${Date.parse(s.end)}`

/** Ajoute des créneaux sans doublon (quel que soit le fuseau d'écriture), dans l'ordre du temps. */
export function mergeSlots(current: TimeSlot[], added: TimeSlot[]): TimeSlot[] {
  const by = new Map([...current, ...added].map((s) => [slotKey(s), { start: s.start, end: s.end }]))
  return [...by.values()].sort((a, b) => Date.parse(a.start) - Date.parse(b.start))
}

/** Créneaux regroupés par jour du fuseau de l'appareil. */
export function byDay<T extends TimeSlot>(slots: T[]): { day: string; slots: T[] }[] {
  const out = new Map<string, T[]>()
  for (const s of slots) {
    const d = new Date(s.start)
    const day = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
    out.set(day, [...(out.get(day) ?? []), s])
  }
  return [...out.entries()].map(([day, list]) => ({ day, slots: list }))
}

/** Le créneau qui rassemble le plus de monde (oui d'abord, puis peut-être). Rien tant que personne n'a dit oui. Une aide, pas une décision. */
export function bestSlot(slots: PollSlotRow[]): string | null {
  const best = [...slots].sort((a, b) => b.yes - a.yes || b.maybe - a.maybe || Date.parse(a.start) - Date.parse(b.start))[0]
  return best && best.yes > 0 ? best.id : null
}

export const STATUS_CHIP: Record<PollStatus, { tone: 'neutral' | 'info' | 'success' | 'warn'; icon: string }> = {
  draft: { tone: 'neutral', icon: 'draft' },
  open: { tone: 'info', icon: 'hourglass' },
  closed: { tone: 'success', icon: 'checkCircle' },
  cancelled: { tone: 'warn', icon: 'x' },
}
