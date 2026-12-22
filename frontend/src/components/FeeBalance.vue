<template>
  <span
    v-if="fee.creditAmount > 0"
    class="balance"
  >
    {{ formatAmount(fee.creditAmount) }} zu viel bezahlt, Gutschrift mit der Ausschüttung
  </span>
  <span
    v-else-if="fee.openAmount > 0 && fee.paidAmount > 0"
    class="balance"
  >
    {{ formatAmount(fee.paidAmount) }} bezahlt, {{ formatAmount(fee.openAmount) }} offen
  </span>
</template>

<script setup>
import { formatAmount } from '@/support/format'

/**
 * What the status of a fee does not say.
 *
 * Only after a corrected ticket (B-31): the payment then belongs to another
 * amount than the one that is asked for now.
 */
defineProps({
  fee: { type: Object, required: true }
})
</script>

<style scoped>
.balance {
  display: block;
  color: var(--gray-600);
  font-size: 0.8125rem;
}
</style>
