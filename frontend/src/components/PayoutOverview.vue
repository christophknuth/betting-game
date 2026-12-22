<template>
  <template v-if="!payout.distributed">
    <p
      v-if="!payout.lastDrawIsOver"
      class="state note"
    >
      <strong>Noch nicht möglich.</strong> Die letzte Ziehung dieses Tippjahres ist am
      {{ formatDate(payout.lastDrawDay) }}, ausgeschüttet wird erst danach.
    </p>
    <p
      v-else-if="payout.missingDraws.length"
      class="state note"
    >
      <strong>Noch nicht möglich.</strong> Bei {{ payout.missingDraws.length }}
      {{ payout.missingDraws.length === 1 ? 'Ziehung' : 'Ziehungen' }} fehlt noch der Gewinn:
      {{ missing }}.
    </p>
  </template>

  <p
    v-if="debtors.length"
    class="state warning"
  >
    <strong>{{ names }} {{ debtors.length === 1 ? 'hat' : 'haben' }} nicht alle Gebühren bezahlt.</strong>
    Die offenen Beträge {{ payout.distributed ? 'wurden' : 'werden' }} vom Anteil abgezogen, zusammen
    {{ formatAmount(payout.totalWithheld) }}. Sie gelten {{ payout.distributed ? 'seit' : 'mit' }} der
    Ausschüttung als beglichen.
  </p>

  <div
    v-if="payout.shares.length"
    class="table-wrap section"
  >
    <table class="data">
      <thead>
        <tr>
          <th scope="col">
            Teilnehmer
          </th>
          <th
            scope="col"
            class="numeric"
          >
            Anteil
          </th>
          <th
            scope="col"
            class="numeric"
          >
            {{ payout.distributed ? 'Verrechnete Gebühren' : 'Offene Gebühren' }}
          </th>
          <th
            v-if="anyCredit"
            scope="col"
            class="numeric"
          >
            Gutschrift
          </th>
          <th
            scope="col"
            class="numeric"
          >
            Auszahlung
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="share in payout.shares"
          :key="share.participantId"
        >
          <td>
            {{ share.displayName }}
            <span
              v-if="!share.isActive"
              class="badge inactive"
            >inaktiv</span>
          </td>
          <td class="numeric">
            {{ formatAmount(share.grossAmount) }}
          </td>
          <td class="numeric">
            {{ share.outstandingFees > 0 ? formatAmount(share.outstandingFees) : '–' }}
          </td>
          <td
            v-if="anyCredit"
            class="numeric"
          >
            {{ share.creditedFees > 0 ? formatAmount(share.creditedFees) : '–' }}
          </td>
          <td class="numeric">
            <strong>{{ formatAmount(share.amount) }}</strong>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { formatAmount, formatDate } from '@/support/format'

/**
 * B-13: what the distribution comes to for each participant.
 *
 * Before it is booked a preview, afterwards what was booked - the API decides
 * which, and the table is the same. The hint about unpaid fees names people
 * instead of counting them: it is what the administrator goes and asks about.
 */
const props = defineProps({
  payout: { type: Object, required: true }
})

/** More dates than this are a list nobody reads; the number says the rest. */
const SHOWN = 5

const missing = computed(() => {
  const days = props.payout.missingDraws
  const shown = days.slice(0, SHOWN).map(formatDate).join(', ')

  return days.length > SHOWN ? `${shown} und ${days.length - SHOWN} weitere` : shown
})

/** Fees paid too much, after a ticket got cheaper (B-31). Rare, so no column without one. */
const anyCredit = computed(() => props.payout.shares.some(share => share.creditedFees > 0))

const debtors = computed(() => props.payout.shares.filter(share => share.outstandingFees > 0))

const names = computed(() =>
  new Intl.ListFormat('de-DE').format(debtors.value.map(share => share.displayName))
)
</script>
