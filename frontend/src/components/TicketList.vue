<template>
  <div
    v-for="ticket in tickets"
    :key="ticket.ticketId"
    class="card"
  >
    <div class="page-header">
      <div>
        <h3>
          {{ formatDate(ticket.periodStart) }} – {{ formatDate(ticket.periodEnd) }}
          <span
            v-if="ticket.superzahl === null"
            class="badge open"
          >Superzahl fehlt</span>
        </h3>
        <p class="subtitle">
          Schein #{{ ticket.ticketId }} · {{ laufzeit(ticket) }} ·
          {{ formatAmount(ticket.totalCost) }}
        </p>
      </div>
      <!-- Once the year is distributed the shares have been cut from it -->
      <button
        v-if="year.status !== 'distributed' && editing !== ticket.ticketId"
        class="btn-secondary correct"
        type="button"
        @click="editing = ticket.ticketId"
      >
        Korrigieren
      </button>
    </div>

    <div
      v-if="outcome?.ticketId === ticket.ticketId"
      class="state warning section outcome"
    >
      <p v-if="outcome.changedFees">
        {{ outcome.changedFees === 1 ? 'Eine Gebühr hat' : `${outcome.changedFees} Gebühren haben` }}
        sich dadurch geändert. Unter
        <RouterLink :to="{ name: 'AdminFees' }">
          Gebühren
        </RouterLink>
        steht, was noch offen ist.
      </p>
      <p v-if="outcome.drawsToCheck.length">
        <strong>Bitte den Gewinn prüfen:</strong>
        {{ outcome.drawsToCheck.map(draw => formatDate(draw.drawDate)).join(', ') }}. Dort hat
        sich durch die Korrektur etwas verschoben, der gebuchte Betrag ist aber stehen
        geblieben. Unter
        <RouterLink :to="{ name: 'AdminDraws' }">
          Ziehungen
        </RouterLink>
        lässt er sich neu eintragen.
      </p>
    </div>

    <TicketCorrection
      v-if="editing === ticket.ticketId"
      :ticket="ticket"
      :year="year"
      @corrected="details => corrected(ticket.ticketId, details)"
      @close="editing = null"
    />
    <!-- Folded: a year is a dozen tickets, and one of them is being looked for -->
    <details v-else>
      <summary>Zahlen auf dem Schein</summary>
      <TicketSlip
        class="section"
        :ticket="ticket"
      />
    </details>
  </div>
</template>

<script setup>
import { ref } from 'vue'
import { RouterLink } from 'vue-router'
import TicketCorrection from '@/components/TicketCorrection.vue'
import TicketSlip from '@/components/TicketSlip.vue'
import { formatAmount, formatDate } from '@/support/format'
import { scheduleLabel } from '@/support/drawSchedule'

/** B-30 and B-31 for the administrator: what was handed in, and putting it right. */
defineProps({
  tickets: { type: Array, required: true },
  year: { type: Object, required: true }
})

const emit = defineEmits(['corrected'])

const editing = ref(null)

/**
 * What the last correction left to do. It stays on the page instead of going
 * by as a notification: it is a list somebody works through on another page.
 */
const outcome = ref(null)

const laufzeit = ticket => {
  const label = scheduleLabel(ticket.durationWeeks, ticket.drawDays)
  const draws = `${ticket.drawCount} ${ticket.drawCount === 1 ? 'Ziehung' : 'Ziehungen'}`

  return label === null ? draws : `${label} · ${draws}`
}

function corrected(ticketId, details) {
  editing.value = null
  outcome.value = details?.changedFees || details?.drawsToCheck?.length ? { ticketId, ...details } : null
  emit('corrected')
}
</script>

<style scoped>
summary {
  color: var(--blue);
  font-weight: 600;
  cursor: pointer;
  margin-bottom: 0.75rem;
}

.outcome p + p {
  margin-top: 0.5rem;
}
</style>
