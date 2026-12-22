<template>
  <p
    v-if="grossAmount !== null && (outstandingFees > 0 || creditedFees > 0)"
    class="state"
    :class="outstandingFees > 0 ? 'warning' : 'note'"
  >
    <template v-if="outstandingFees > 0 && distributed">
      <strong>Bei der Ausschüttung waren nicht alle Gebühren bezahlt.</strong>
      Deshalb wurden {{ formatAmount(outstandingFees) }} mit dem Anteil verrechnet.
      Nachzuzahlen ist nichts mehr.
    </template>
    <template v-else-if="outstandingFees > 0">
      <strong>Für dieses Tippjahr sind nicht alle Gebühren bezahlt.</strong>
      Offen sind noch {{ formatAmount(outstandingFees) }}.
    </template>
    <template v-if="creditedFees > 0">
      Ein Tippschein wurde nachträglich günstiger. Dadurch sind
      {{ formatAmount(creditedFees) }} zu viel bezahlt, die dem Anteil gutgeschrieben
      {{ distributed ? 'wurden' : 'werden' }}.
    </template>
    <template v-if="amount !== grossAmount">
      Der Anteil {{ amount > grossAmount ? 'erhöht' : 'verringert' }} sich dadurch
      von {{ formatAmount(grossAmount) }} auf {{ formatAmount(amount) }}.
    </template>
  </p>
</template>

<script setup>
import { formatAmount } from '@/support/format'

/**
 * B-04: why the share is not what was won.
 *
 * All figures come from the API and are only put into a sentence here - the
 * share does not go below zero, so subtracting one from the other in the
 * browser would be wrong exactly for whoever owes the most.
 */
defineProps({
  grossAmount: { type: Number, default: null },
  outstandingFees: { type: Number, default: null },
  /** Paid too much, because a ticket was corrected after the payment (B-31). */
  creditedFees: { type: Number, default: 0 },
  amount: { type: Number, default: null },
  /** Booked: what was owed is settled, and saying "open" would ask for it again. */
  distributed: { type: Boolean, default: false }
})
</script>
