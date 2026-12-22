<template>
  <div class="card section">
    <h3>Ausschüttung korrigieren</h3>
    <!-- What is booked at the moment, handed in by the page -->
    <slot />
    <p class="state note">
      Hier werden die Anteile neu berechnet, etwa weil eine Zahlung vor der Ausschüttung nicht
      gebucht war oder jemand irrtümlich als inaktiv galt. War der Gewinn einer Ziehung falsch,
      lässt er sich unter
      <RouterLink :to="{ name: 'AdminDraws' }">
        Ziehungen
      </RouterLink>
      ändern — die Anteile ändern sich dann mit.
    </p>
    <form @submit.prevent="submit">
      <div class="field">
        <label for="pc-reason">Begründung</label>
        <textarea
          id="pc-reason"
          v-model="reason"
          rows="2"
          required
        />
        <span class="hint">
          Bleibt zusammen mit der bisherigen Verteilung in der Event-Historie sichtbar.
        </span>
      </div>
      <fieldset
        v-if="settledFees.length"
        class="field"
      >
        <legend>Verrechnete Gebühren, die doch schon bezahlt waren</legend>
        <div
          v-for="fee in settledFees"
          :key="fee.feeId"
          class="settled-fee"
        >
          <label class="checkbox">
            <input
              v-model="paid"
              type="checkbox"
              :value="fee.feeId"
            >
            {{ fee.displayName }}, {{ formatDate(fee.periodStart) }} – {{ formatDate(fee.periodEnd) }},
            {{ formatAmount(fee.amount - (fee.paidAmount ?? 0)) }}
          </label>
          <template v-if="paid.includes(fee.feeId)">
            <label :for="`pc-paid-${fee.feeId}`">bezahlt am</label>
            <input
              :id="`pc-paid-${fee.feeId}`"
              v-model="paidAt[fee.feeId]"
              type="date"
              required
            >
          </template>
        </div>
        <span class="hint">
          Nur für Zahlungen, die vor der Ausschüttung eingegangen sind und nicht gebucht waren.
        </span>
      </fieldset>
      <button
        class="btn-danger"
        type="submit"
        :disabled="command.pending || !complete"
      >
        {{ command.pending ? 'Wird gesendet …' : 'Anteile neu berechnen' }}
      </button>
      <CommandFeedback :command="command" />
    </form>
  </div>
</template>

<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import CommandFeedback from '@/components/CommandFeedback.vue'
import api from '@/services/api'
import { useCommand, useQuery } from '@/composables/useCommand'
import { formatAmount, formatDate } from '@/support/format'

/**
 * B-29, the half without new winnings: work the shares out again.
 *
 * There is no field for an amount, on purpose. Shares are never typed in - they
 * follow from the winnings, from who still plays and from who paid, and a
 * mistake is put right in whichever of those it was made.
 *
 * Who paid can only be put right here. The distribution settled every open fee,
 * so the fee list takes no payment for one any more - and one that had been
 * paid in time, only never booked, came off that person's share by mistake.
 */
const props = defineProps({
  tippYearId: { type: Number, required: true }
})

const emit = defineEmits(['corrected'])

const command = useCommand()
const fees = useQuery()
const reason = ref('')
const paid = ref([])
const paidAt = reactive({})

const settledFees = computed(() => fees.data?.fees ?? [])

const complete = computed(() =>
  reason.value.trim() !== '' && paid.value.every(feeId => paidAt[feeId])
)

const loadFees = () =>
  fees.load(() => api.admin.getFees({ tippYearId: props.tippYearId, paymentStatus: 'offset' }))

watch(() => props.tippYearId, () => {
  paid.value = []
  loadFees()
}, { immediate: true })

async function submit() {
  if (!complete.value) {
    return
  }

  const payments = paid.value.map(feeId => ({ feeId, paidAt: paidAt[feeId] }))
  const accepted = await command.run(key => api.admin.correctPayout(props.tippYearId, {
    reason: reason.value.trim(),
    ...(payments.length ? { payments } : {})
  }, key))

  // Refused, the text stays: the reason is still the right one.
  if (accepted) {
    reason.value = ''
    paid.value = []
    loadFees()
    emit('corrected')
  }
}
</script>

<style scoped>
fieldset {
  border: none;
  padding: 0;
}

.settled-fee {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem 1rem;
}
</style>
