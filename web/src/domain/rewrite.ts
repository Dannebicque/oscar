/**
 * Ce que l'utilisateur a écrit lui-même, à reformuler : le haut du message, avant la signature, un message transféré ou une citation.
 * Le reste (`after`) ne part pas au modèle et revient intact.
 */
export function splitWritten(body: string, marks: string[]): { before: string; written: string; after: string } {
  const cuts = marks.filter((m) => m.trim()).map((m) => body.indexOf(m.trim()))
  cuts.push(body.search(/^(-- ?$|>)/m))
  const cut = Math.min(body.length, ...cuts.filter((i) => i >= 0))
  const head = body.slice(0, cut)
  const written = head.trim()
  if (!written) return { before: '', written: '', after: body }
  const start = head.indexOf(written)
  return { before: head.slice(0, start), written, after: head.slice(start + written.length) + body.slice(cut) }
}
