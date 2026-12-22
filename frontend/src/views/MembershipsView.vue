<template>
  <ParticipantScope>
    <div class="page-header">
      <div>
        <h1>Meine Teilnahmen</h1>
        <p class="subtitle">
          Je Tippjahr alle Tippscheine — und ob die eigene Reihe darauf stand.
        </p>
      </div>
    </div>

    <div
      v-if="query.loading"
      class="state loading"
    >
      Wird geladen …
    </div>
    <div
      v-else-if="query.error"
      class="state error"
    >
      {{ query.error }}
    </div>
    <div
      v-else-if="!memberships.length"
      class="state empty"
    >
      Keine Teilnahme hinterlegt. In ein Tippjahr aufgenommen wird man vom Administrator.
    </div>

    <div
      v-for="membership in memberships"
      :key="membership.membershipId"
      class="card"
    >
      <div class="page-header">
        <div>
          <h3>{{ membership.tippYearName }}</h3>
        </div>
        <span
          class="badge"
          :class="membership.status"
        >{{ statusLabel(membership.status) }}</span>
      </div>

      <dl class="facts section">
        <dt>Beigetreten</dt>
        <dd>{{ formatDateTime(membership.joinedAt) }}</dd>

        <template v-if="membership.leftAt">
          <dt>Ausgetreten</dt>
          <dd>{{ formatDateTime(membership.leftAt) }}</dd>
        </template>
      </dl>

      <div
        v-if="!membership.tickets.length"
        class="state empty"
      >
        Für dieses Tippjahr wurde noch kein Tippschein eingereicht.
      </div>

      <div
        v-else
        class="table-wrap"
      >
        <table class="data">
          <thead>
            <tr>
              <th scope="col">
                Zeitraum
              </th>
              <th scope="col">
                Laufzeit
              </th>
              <th scope="col">
                Ziehungen
              </th>
              <th scope="col">
                Status
              </th>
              <th scope="col">
                Eigene Reihe
              </th>
              <th scope="col" />
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="ticket in membership.tickets"
              :key="ticket.ticketId"
            >
              <!-- The period identifies the ticket; its id is a number nobody
                   here can do anything with. -->
              <td>{{ formatDate(ticket.periodStart) }} – {{ formatDate(ticket.periodEnd) }}</td>
              <!-- Leer bei Scheinen, die vor der Erfassung der Laufzeit
                   eingereicht wurden — die Ziehungen daneben stehen trotzdem. -->
              <td>{{ scheduleLabel(ticket.durationWeeks, ticket.drawDays) ?? '—' }}</td>
              <td class="numeric">
                {{ ticket.drawCount }}
              </td>
              <td>
                <span
                  class="badge"
                  :class="ticket.status"
                >{{ statusLabel(ticket.status) }}</span>
              </td>
              <td>
                <span
                  v-if="ticket.ownRowIncluded"
                  class="badge ok"
                >dabei</span>
                <span
                  v-else
                  class="badge failed"
                >nicht dabei</span>
              </td>
              <td>
                <button
                  type="button"
                  class="btn-link show-ticket"
                  :aria-expanded="opened === ticket.ticketId"
                  @click="toggle(membership.tippYearId, ticket.ticketId)"
                >
                  {{ opened === ticket.ticketId ? 'schließen' : 'Zahlen ansehen' }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <!-- B-30: to compare with the slip while a mistake can still be put right -->
      <div
        v-if="membership.tickets.some(ticket => ticket.ticketId === opened)"
        class="section opened"
      >
        <div
          v-if="slips.error"
          class="state error"
        >
          {{ slips.error }}
        </div>
        <template v-else-if="slip">
          <h4>Schein {{ formatDate(slip.periodStart) }} – {{ formatDate(slip.periodEnd) }}</h4>
          <TicketSlip
            :ticket="slip"
            :participant-id="authStore.participantId"
          />
          <p class="state note">
            Stimmt etwas nicht mit dem Schein überein? Der Administrator kann es korrigieren.
          </p>
        </template>
        <div
          v-else
          class="state loading"
        >
          Wird geladen …
        </div>
      </div>

      <p
        v-if="hasMissedTicket(membership)"
        class="state note"
      >
        Auf den mit „nicht dabei“ markierten Scheinen fehlt die eigene Reihe — bei einem
        unterjährigen Beitritt ist das der Normalfall und keine Lücke in den Daten.
      </p>
    </div>
  </ParticipantScope>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import ParticipantScope from '@/components/ParticipantScope.vue'
import TicketSlip from '@/components/TicketSlip.vue'
import api from '@/services/api'
import { useQuery } from '@/composables/useCommand'
import { useAuthStore } from '@/stores/auth'
import { formatDate, formatDateTime, statusLabel } from '@/support/format'
import { scheduleLabel } from '@/support/drawSchedule'

const authStore = useAuthStore()
const query = useQuery()

const memberships = computed(() => query.data?.memberships ?? [])

const slips = useQuery()
const opened = ref(null)

const slip = computed(() =>
  (slips.data?.tickets ?? []).find(ticket => ticket.ticketId === opened.value) ?? null
)

// Loaded anew each time rather than kept: whoever looks a second time does so
// because something should have been corrected in between.
function toggle(tippYearId, ticketId) {
  opened.value = opened.value === ticketId ? null : ticketId

  if (opened.value !== null) {
    slips.load(() => api.getTickets(tippYearId))
  }
}

const hasMissedTicket = (membership) => membership.tickets.some(ticket => !ticket.ownRowIncluded)

onMounted(() => {
  if (authStore.participantId) {
    query.load(() => api.getMemberships(authStore.participantId))
  }
})
</script>

<style scoped>
.opened {
  margin-top: 1.5rem;
}

.opened .state.note {
  margin-top: 1rem;
}
</style>
