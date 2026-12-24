import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'

import WinningsEntry from '@/components/WinningsEntry.vue'

/**
 * B-23: the winnings are entered as one sum for the ticket or class by class.
 *
 * What matters is the shape that leaves the component, because the API tells
 * the two apart by exactly that: a `totalAmount`, or a `winningClasses` list of
 * what *one* row of each class was paid, which it multiplies out itself.
 * Sending both is a contradiction the API rejects, so "only one of them, ever"
 * is the rule under test - together with the running total, which has to be the
 * same multiplication the backend will do.
 *
 * B-27 adds the case where there is nothing to enter: no row reached a class,
 * so the only figure the draw can have is zero. The fields go away entirely and
 * a button takes their place - the form used to stay on screen with one option
 * greyed out, which read as an entry somebody had forgotten to make.
 */
describe('WinningsEntry', () => {
  // Two rows in class 5, one in class 8 - as the read model reports them once
  // the draw has been recorded.
  const ACHIEVED = [
    { winningClass: 5, rowCount: 2, amount: 0 },
    { winningClass: 8, rowCount: 1, amount: 0 }
  ]

  function mountEntry(winningClasses = ACHIEVED) {
    return mount(WinningsEntry, { props: { drawId: 3, winningClasses } })
  }

  const submitted = entry => entry.emitted('submit')?.at(-1)[0] ?? null

  async function chooseClasses(entry) {
    await entry.findAll('input[type="radio"]')[1].setValue()
  }

  /** The amount fields, which MoneyInput renders as text with a decimal keypad. */
  const amountFields = entry => entry.findAll('input[inputmode="decimal"]')

  it('sends the ticket total on its own, typed the German way', async () => {
    const entry = mountEntry()

    await amountFields(entry)[0].setValue('123,45')
    await entry.find('form').trigger('submit')

    expect(submitted(entry)).toEqual({ totalAmount: 123.45 })
  })

  it('offers only the classes rows of the ticket actually reached', async () => {
    const entry = mountEntry()
    await chooseClasses(entry)

    expect(amountFields(entry)).toHaveLength(2)
    expect(entry.text()).toContain('4 Richtige + SZ')
    expect(entry.text()).toContain('2 Reihen')
    expect(entry.text()).not.toContain('6 Richtige')
  })

  it('sends the amount per row, and no total with it', async () => {
    const entry = mountEntry()
    await chooseClasses(entry)

    await amountFields(entry)[0].setValue('150')
    await entry.find('form').trigger('submit')

    expect(submitted(entry)).toEqual({
      winningClasses: [{ winningClass: 5, amountPerRow: 150 }]
    })
  })

  it('multiplies by the rows of the class for the running total', async () => {
    const entry = mountEntry()
    await chooseClasses(entry)

    const fields = amountFields(entry)
    await fields[0].setValue('12,30')
    await fields[1].setValue('5,00')

    // 2 x 12,30 + 1 x 5,00
    expect(entry.text()).toContain('29,60')
  })

  it('multiplies in cents, so three rows at 0,07 are exactly 0,21', async () => {
    const entry = mountEntry([{ winningClass: 8, rowCount: 3, amount: 0 }])
    await chooseClasses(entry)

    await amountFields(entry)[0].setValue('0,07')

    expect(entry.text()).toContain('0,21')
  })

  // --- B-32: imported quotes ---

  const QUOTES = {
    drawDate: '2026-12-23',
    fetchedAt: '2026-12-24T11:00:03+00:00',
    winningClasses: [
      { winningClass: 1, amountPerRow: 0 },
      { winningClass: 5, amountPerRow: 198.2 },
      { winningClass: 8, amountPerRow: 10.9 }
    ]
  }

  const mountWithQuotes = (props = {}) =>
    mount(WinningsEntry, { props: { drawId: 3, winningClasses: ACHIEVED, quotes: QUOTES, ...props } })

  it('fills in the imported quotes and sends nothing by itself', () => {
    const entry = mountWithQuotes()

    expect(amountFields(entry).map(field => field.element.value)).toEqual(['198,20', '10,90'])
    expect(entry.text()).toContain('die Bestätigung steht noch aus')
    // 2 x 198,20 + 1 x 10,90
    expect(entry.text()).toContain('407,30')
    expect(submitted(entry)).toBeNull()
  })

  it('books them per class once they are confirmed', async () => {
    const entry = mountWithQuotes()

    expect(entry.find('button').text()).toBe('Gewinn bestätigen')
    await entry.find('form').trigger('submit')

    expect(submitted(entry)).toEqual({
      winningClasses: [
        { winningClass: 5, amountPerRow: 198.2 },
        { winningClass: 8, amountPerRow: 10.9 }
      ]
    })
  })

  it('takes what the administrator changed instead of the quote', async () => {
    const entry = mountWithQuotes()

    await amountFields(entry)[1].setValue('11,00')
    await entry.find('form').trigger('submit')

    expect(submitted(entry).winningClasses[1]).toEqual({ winningClass: 8, amountPerRow: 11 })
  })

  it('fills them in when they arrive after the draw', async () => {
    const entry = mountWithQuotes({ quotes: null })
    expect(entry.text()).toContain('Gewinn eintragen')

    await entry.setProps({ quotes: QUOTES })

    expect(amountFields(entry).map(field => field.element.value)).toEqual(['198,20', '10,90'])
  })

  it('leaves a total somebody has begun to enter alone', async () => {
    const entry = mountWithQuotes({ quotes: null })
    await amountFields(entry)[0].setValue('50')

    await entry.setProps({ quotes: QUOTES })
    await entry.find('form').trigger('submit')

    expect(submitted(entry)).toEqual({ totalAmount: 50 })
  })

  it('fills in a class that a corrected draw brings along', async () => {
    const entry = mountWithQuotes({ winningClasses: [ACHIEVED[0]] })

    await entry.setProps({ winningClasses: ACHIEVED })

    expect(amountFields(entry).map(field => field.element.value)).toEqual(['198,20', '10,90'])
  })

  it('does not hold quotes against winnings that are booked', () => {
    const entry = mountWithQuotes({ status: 'evaluated' })

    expect(entry.text()).not.toContain('Bestätigung steht noch aus')
    expect(entry.text()).toContain('Gewinn eintragen')
  })

  it('suggests nothing where a class the ticket reached was paid nothing', () => {
    const entry = mountWithQuotes({ winningClasses: [{ winningClass: 1, rowCount: 1, amount: 0 }] })

    expect(entry.text()).not.toContain('Bestätigung steht noch aus')
  })

  // --- B-27: nothing was won ---

  it('shows no fields at all where no row reached a class', () => {
    const entry = mountEntry([])

    expect(entry.find('form').exists()).toBe(false)
    expect(entry.findAll('input')).toHaveLength(0)
    expect(entry.text()).toContain('Keine Reihe')
  })

  it('offers to close the draw instead, and sends a total of zero', async () => {
    const entry = mountEntry([])

    await entry.find('button').trigger('click')

    expect(submitted(entry)).toEqual({ totalAmount: 0 })
  })

  it('says the draw is closed rather than offering to close it again', () => {
    const entry = mount(WinningsEntry, {
      props: { drawId: 3, winningClasses: [], status: 'evaluated' }
    })

    expect(entry.find('button').exists()).toBe(false)
    expect(entry.text()).toContain('Bereits ohne Gewinn abgeschlossen')
  })

  it('keeps both ways of entering open while classes were reached', () => {
    // The status does not narrow the entry down: a draw whose figures were
    // wrong is corrected by recording them again.
    const entry = mount(WinningsEntry, {
      props: { drawId: 3, winningClasses: ACHIEVED, status: 'evaluated' }
    })

    expect(entry.findAll('input[type="radio"]')).toHaveLength(2)
    expect(entry.findAll('input[type="radio"]')[1].attributes('disabled')).toBeUndefined()
  })

  it('will not submit an empty entry', async () => {
    const entry = mountEntry()

    expect(entry.find('button').attributes('disabled')).toBeDefined()

    await chooseClasses(entry)
    expect(entry.find('button').attributes('disabled')).toBeDefined()

    await amountFields(entry)[0].setValue('5')
    expect(entry.find('button').attributes('disabled')).toBeUndefined()
  })

  it('reports a running command instead of accepting a second one', async () => {
    const entry = mountEntry()
    await entry.setProps({ pending: true })

    await amountFields(entry)[0].setValue('10')

    expect(entry.find('button').attributes('disabled')).toBeDefined()
    expect(entry.text()).toContain('Wird gesendet')
  })

  describe('in a distributed year (B-29)', () => {
    const mountCorrection = (props = {}) => mount(WinningsEntry, {
      props: { drawId: 3, winningClasses: ACHIEVED, status: 'evaluated', reasonRequired: true, ...props }
    })

    it('does not send anything without a reason', async () => {
      const entry = mountCorrection()
      await amountFields(entry)[0].setValue('120')

      expect(entry.find('button[type=submit]').element.disabled).toBe(true)
      await entry.find('form').trigger('submit')
      expect(submitted(entry)).toBeNull()

      await entry.find('textarea').setValue('   ')
      expect(entry.find('button[type=submit]').element.disabled, 'blanks are not a reason').toBe(true)
    })

    it('sends the reason along with the winnings', async () => {
      const entry = mountCorrection()
      await entry.find('textarea').setValue('Quote falsch abgelesen')
      await amountFields(entry)[0].setValue('120')
      await entry.find('form').trigger('submit')

      expect(submitted(entry)).toEqual({ reason: 'Quote falsch abgelesen', totalAmount: 120 })
    })

    it('asks for one to close a forgotten draw without winnings as well', async () => {
      const entry = mountCorrection({ winningClasses: [], status: 'drawn' })
      expect(entry.find('button').element.disabled).toBe(true)

      await entry.find('textarea').setValue('Ziehung vergessen')
      await entry.find('button').trigger('click')

      expect(submitted(entry)).toEqual({ reason: 'Ziehung vergessen', totalAmount: 0 })
    })
  })

  it('asks for no reason as long as nothing has been distributed', () => {
    expect(mountEntry().find('textarea').exists()).toBe(false)
  })
})
