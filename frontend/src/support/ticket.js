/**
 * What handing in a ticket (B-12) and correcting one (B-31) have in common.
 *
 * Form values are strings where the browser makes them strings; what goes to
 * the API is put together here, once for both.
 */

export const emptyTicket = () => ({
  periodStart: '',
  // Both draw days is what the syndicate plays; the Laufzeit is the one number
  // that genuinely differs from ticket to ticket.
  durationWeeks: '',
  drawDays: 'both',
  superzahl: '',
  lotteryReference: ''
})

/** The ticket as the API lists it, in the shape of the form. */
export const ticketForm = ticket => ({
  periodStart: ticket.periodStart,
  durationWeeks: ticket.durationWeeks ?? '',
  drawDays: ticket.drawDays ?? '',
  superzahl: ticket.superzahl ?? '',
  lotteryReference: ticket.lotteryReference ?? ''
})

/**
 * The Superzahl a Losnummer carries: the last of its seven digits.
 *
 * A copy of `Superzahl::fromLosnummer()`, which has the last word. Here it
 * keeps the form from asking for a number that is already in the one above it.
 *
 * @returns {number|null} null for any other reference
 */
export function superzahlOf(reference) {
  const digits = String(reference).replace(/\s+/g, '')

  return /^\d{7}$/.test(digits) ? Number(digits.at(-1)) : null
}

/**
 * Empty fields are left out rather than sent empty. So is a Superzahl the
 * Losnummer answers: a digit typed before it would contradict it otherwise.
 */
export function ticketPayload(ticket) {
  const { periodStart, durationWeeks, drawDays, superzahl, lotteryReference } = ticket
  const typed = superzahl !== '' && superzahl !== null && superzahlOf(lotteryReference) === null

  return {
    periodStart,
    ...(durationWeeks === '' ? {} : { durationWeeks: Number(durationWeeks), drawDays }),
    ...(typed ? { superzahl: Number(superzahl) } : {}),
    ...(lotteryReference === '' ? {} : { lotteryReference })
  }
}
