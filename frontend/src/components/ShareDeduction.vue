<template>
  <p
    v-if="outstandingFees > 0 && grossAmount !== null"
    class="state warning"
  >
    <strong>Für dieses Tippjahr sind nicht alle Gebühren bezahlt.</strong>
    Offen sind noch {{ formatAmount(outstandingFees) }}. Der Anteil verringert sich dadurch
    von {{ formatAmount(grossAmount) }} auf {{ formatAmount(amount) }}.
  </p>
</template>

<script setup>
import { formatAmount } from '@/support/format'

/**
 * B-04: why the share is smaller than what was won.
 *
 * All three figures come from the API and are only put into a sentence here -
 * the share does not go below zero, so subtracting one from the other in the
 * browser would be wrong exactly for whoever owes the most.
 */
defineProps({
  grossAmount: { type: Number, default: null },
  outstandingFees: { type: Number, default: null },
  amount: { type: Number, default: null }
})
</script>
