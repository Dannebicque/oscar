import type { Poll, PollInput, PollInvitation, PollInviteeView, PollReply, PollResult, RemotePoll } from '../domain/types'
import { ApiError, type PollsApi } from './types'

/** Sondages simulés (démo hors ligne et tests) : assez fidèle pour les écrans, rien ne part. */
export function mockPolls(): PollsApi {
  let polls: Poll[] = []
  let seq = 0
  let remotes: RemotePoll[] = []
  const at = (days: number, hour: number, minute = 0) => { const d = new Date(); d.setDate(d.getDate() + days); d.setHours(hour, minute, 0, 0); return d.toISOString() }
  const find = (id: string) => { const p = polls.find((x) => x.id === id); if (!p) throw new ApiError(404, 'Sondage inconnu.'); return p }
  const copy = <T>(v: T): T => JSON.parse(JSON.stringify(v)) as T
  const result = (p: Poll): PollResult => ({ poll: copy(p), failed: [], calendarFailures: 0 })
  const build = (id: string, i: PollInput): Poll => ({
    id, title: i.title, description: i.description, location: i.location, message: i.message, mode: i.mode, status: 'draft', visibility: i.visibility,
    chosenSlotId: null, deadline: i.deadline, accepting: false, calendarId: i.calendarId, mailAccountId: i.mailAccountId, createdAt: new Date().toISOString(),
    slots: i.slots.map((s, n) => ({ ...s, id: `${id}-s${n}`, yes: 0, maybe: 0, no: 0, bookedBy: null })),
    invitees: i.invitees.map((v, n) => ({ id: `${id}-i${n}`, email: v.email, name: v.name ?? v.email.split('@')[0], sentAt: null, respondedAt: null, answers: {}, comment: '', inOscar: false, link: `https://oscar.example/repondre#t=${id}${n}`, reminderCount: 0, remindedAt: null, remindable: false })),
  })
  const view: PollInviteeView = {
    title: 'Réunion de rentrée', description: '', location: 'Salle B12', organizer: 'Claire', mode: 'vote', status: 'open', visibility: 'hidden', chosenSlotId: null,
    me: { name: 'David', answers: {}, comment: '', respondedAt: null },
    slots: [{ id: 'a', start: at(3, 10), end: at(3, 11), available: true, mine: false }, { id: 'b', start: at(4, 14), end: at(4, 15), available: true, mine: false }],
    ics: null, deadline: null, accepting: true,
  }
  const answered = (reply: PollReply): PollInviteeView => {
    view.me = { ...view.me, answers: reply.answers ?? (reply.slotId ? { [reply.slotId]: 'yes' } : {}), comment: reply.comment ?? '', respondedAt: new Date().toISOString() }
    return copy(view)
  }

  return {
    async suggest(p) {
      return {
        criteria: p.criteria ?? { duration: 15, from: at(1, 12).slice(0, 10), to: at(14, 12).slice(0, 10), ranges: [['09:00', '12:00']], weekdays: [1, 2, 3, 4, 5], excluded: [] },
        assumed: p.sentence ? ['hours'] : [], ai: false, busy: 1, truncated: false,
        slots: [{ start: at(2, 9), end: at(2, 9, 15) }, { start: at(2, 9, 15), end: at(2, 9, 30) }],
      }
    },
    async list() { return copy(polls) },
    async get(id) { return copy(find(id)) },
    async create(i) { const p = build(`p${++seq}`, i); polls = [p, ...polls]; return copy(p) },
    async update(id, i) { find(id); const p = build(id, i); polls = polls.map((x) => (x.id === id ? p : x)); return copy(p) },
    async remove(id) { polls = polls.filter((p) => p.id !== id) },
    async send(id) { const p = find(id); p.status = 'open'; p.accepting = true; p.invitees.forEach((i) => { i.sentAt = new Date().toISOString(); i.remindable = true }); return result(p) },
    async addInvitees(id, emails) {
      const p = find(id)
      p.invitees.push(...emails.map((email, n) => ({ id: `${id}-x${++seq}${n}`, email, name: email.split('@')[0], sentAt: new Date().toISOString(), respondedAt: null, answers: {}, comment: '', inOscar: false, link: '', reminderCount: 0, remindedAt: null, remindable: false })))
      return result(p)
    },
    async resend(id) { return result(find(id)) },
    async choose(id, slotId) { const p = find(id); p.status = 'closed'; p.chosenSlotId = slotId; return result(p) },
    async close(id) { const p = find(id); p.status = 'closed'; return result(p) },
    async cancel(id) { const p = find(id); p.status = 'cancelled'; return result(p) },
    async syncCalendar(id) { return result(find(id)) },
    async setDeadline(id, deadline) { const p = find(id); p.deadline = deadline; return result(p) },
    async remind(id, ids) {
      const p = find(id)
      for (const i of p.invitees.filter((v) => ids.includes(v.id))) { i.reminderCount++; i.remindedAt = new Date().toISOString(); i.remindable = false }
      return result(p)
    },
    async remote() { return copy(remotes) },
    async addRemote(link) {
      const host = /^https?:\/\/([^/]+)\/repondre#t=/.exec(link)?.[1]
      if (!host) throw new ApiError(422, 'Ce n’est pas un lien de sondage Oscar.')
      const r: RemotePoll = { id: `r${++seq}`, holdCalendarId: null, host, gone: false, fetchedAt: new Date().toISOString(), ...copy(view) }
      remotes = [r, ...remotes]
      return copy(r)
    },
    async refreshRemote(id) { return copy(remotes.find((r) => r.id === id)!) },
    async answerRemote(id, reply, calendarId) {
      remotes = remotes.map((r) => (r.id === id ? { ...r, holdCalendarId: calendarId, me: { ...r.me, answers: reply.answers ?? {}, respondedAt: new Date().toISOString() } } : r))
      return copy(remotes.find((r) => r.id === id)!)
    },
    async forgetRemote(id) { remotes = remotes.filter((r) => r.id !== id) },
    async invitations(): Promise<PollInvitation[]> { return [] },
    async answerInvitation(id, reply, calendarId) { return { id, holdCalendarId: calendarId, ...answered(reply) } },
    async publicView(token) { if (!token) throw new ApiError(404, 'Ce lien ne mène à aucun sondage.'); return copy(view) },
    async publicRespond(_token, reply) { return answered(reply) },
  }
}
