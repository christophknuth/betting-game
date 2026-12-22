/**
 * What the next tipp year probably looks like (B-10).
 *
 * The syndicate's year begins in December and ends with November. Only a
 * suggestion: the API takes any range that overlaps no other year, and the form
 * lets everything be changed.
 *
 * Works on 'YYYY-MM-DD' throughout. Those compare correctly as the strings they
 * are, and no time zone can move one of them to the day before.
 */

const DECEMBER = '12'

/** The day itself where it lies in December, otherwise the next 1 December. */
function inDecember(day) {
  return day.slice(5, 7) === DECEMBER ? day : `${day.slice(0, 4)}-12-01`
}

/** The day after, across the end of a month or year. */
export function dayAfter(day) {
  const date = new Date(`${day}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + 1)

  return date.toISOString().slice(0, 10)
}

export function beginsInDecember(startDate) {
  return startDate.slice(5, 7) === DECEMBER
}

/**
 * The year after the last one there is - or the one today lies in, where there
 * is none yet or the last one is long over.
 *
 * @param {{endDate: string}[]} years
 * @param {string} today 'YYYY-MM-DD'
 * @returns {{name: string, startDate: string, endDate: string}}
 */
export function suggestedTippYear(years, today) {
  const calendarYear = Number(today.slice(0, 4))
  const current = `${beginsInDecember(today) ? calendarYear : calendarYear - 1}-12-01`

  const startDate = years
    .map(year => inDecember(dayAfter(year.endDate)))
    .reduce((latest, start) => (start > latest ? start : latest), current)

  const first = Number(startDate.slice(0, 4))

  return {
    name: `Tippjahr ${first}/${String((first + 1) % 100).padStart(2, '0')}`,
    startDate,
    endDate: `${first + 1}-11-30`
  }
}
