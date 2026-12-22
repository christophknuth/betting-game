<template>
  <p class="back">
    <RouterLink :to="{ name: 'AdminTippYears' }">
      ← Alle Tippjahre
    </RouterLink>
  </p>

  <div
    v-if="years.loading && !year"
    class="state loading"
  >
    Wird geladen …
  </div>
  <div
    v-else-if="years.error"
    class="state error"
  >
    {{ years.error }}
  </div>
  <div
    v-else-if="!year"
    class="state empty"
  >
    Das Tippjahr #{{ tippYearId }} gibt es nicht.
  </div>

  <template v-else>
    <div class="page-header">
      <div>
        <h1>{{ year.name }}</h1>
        <p class="subtitle">
          #{{ year.tippYearId }} · {{ formatDate(year.startDate) }} –
          {{ formatDate(year.endDate) }} · {{ formatAmount(year.ticketCostPerRow) }} je Reihe
          und Ziehung
        </p>
      </div>
      <div class="header-actions">
        <!-- B-18: derselbe Statuswechsel wie in der Liste, hier am Jahr selbst -->
        <TippYearStatusSelect
          :year="year"
          @changed="reload"
        />
        <button
          class="btn-secondary"
          :disabled="years.loading || periods.loading"
          @click="reload"
        >
          Aktualisieren
        </button>
      </div>
    </div>

    <!-- What is still missing on this year, with the matching action in place -->
    <TippYearChecklist
      class="section"
      :year="year"
      :periods="betPeriods"
      :participants="participants"
      :running-year="runningYear"
      @changed="reload"
    />

    <div
      v-if="betPeriods.length"
      class="card section table-wrap"
    >
      <h3>Tippperioden</h3>
      <table class="data">
        <thead>
          <tr>
            <th scope="col">
              ID
            </th>
            <th scope="col">
              Name
            </th>
            <th scope="col">
              Zeitraum
            </th>
            <th
              scope="col"
              class="numeric"
            >
              Folge
            </th>
            <th
              scope="col"
              class="numeric"
            >
              Reihen
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="period in betPeriods"
            :key="period.betPeriodId"
          >
            <td>#{{ period.betPeriodId }}</td>
            <td>{{ period.name }}</td>
            <td>{{ formatDate(period.startDate) }} – {{ formatDate(period.endDate) }}</td>
            <td class="numeric">
              {{ period.sequence }}
            </td>
            <td class="numeric">
              {{ period.betRowCount }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- B-19, B-20. A distributed year is done; what follows it is on its way -->
    <TippYearSuccessor
      v-if="year.status !== 'distributed'"
      :year="year"
      :years="years.data?.tippYears ?? []"
      @changed="reload"
    />

    <!--
      Below here is running operations, not setup: a ticket is submitted every
      month and the distribution happens once at the end. Keeping them in the
      same stack of forms as "create a tipp year" was what made the page read
      like a pile of unrelated fields.
    -->
    <h2 class="section-title">
      Laufender Betrieb
    </h2>

    <!-- B-12 -->
    <div class="card section">
      <h3>Tippschein erfassen</h3>
      <form @submit.prevent="submitTicket">
        <TicketFields
          v-model:ticket="newTicket"
          :year="year"
          id-prefix="t"
        />
        <p
          v-if="year.status !== 'running'"
          class="state note"
        >
          <strong>{{ year.name }} läuft nicht.</strong> Ein Tippschein wird nur von
          einem laufenden Tippjahr angenommen — siehe die Checkliste oben.
        </p>
        <p class="state note">
          Der Schein übernimmt die Reihen aller aktiven Teilnehmer und erzeugt je Teilnehmer
          eine Gebühr. Eine spätere Korrektur einer Reihe ändert ihn nicht mehr.
        </p>
        <button
          class="btn-primary"
          :disabled="submitTicketCmd.pending"
          type="submit"
        >
          {{ submitTicketCmd.pending ? 'Wird gesendet …' : 'Tippschein einreichen' }}
        </button>
        <CommandFeedback :command="submitTicketCmd" />
      </form>
    </div>

    <!-- B-30, B-31 -->
    <div class="section">
      <h3 class="list-title">
        Abgegebene Tippscheine
      </h3>
      <div
        v-if="tickets.error"
        class="state error"
      >
        {{ tickets.error }}
      </div>
      <div
        v-else-if="tickets.data && !tickets.data.tickets.length"
        class="state empty"
      >
        Für dieses Tippjahr wurde noch kein Tippschein eingereicht.
      </div>
      <TicketList
        v-else-if="tickets.data"
        :tickets="tickets.data.tickets"
        :year="year"
        @corrected="reload"
      />
    </div>

    <!-- B-29: einmal ausgeschüttet, bleibt nur noch die Korrektur -->
    <PayoutCorrection
      v-if="year.status === 'distributed'"
      :tipp-year-id="year.tippYearId"
      @corrected="reload"
    >
      <PayoutOverview
        v-if="payoutQuery.data"
        :payout="payoutQuery.data"
      />
    </PayoutCorrection>

    <!-- B-13 -->
    <div
      v-else
      class="card section"
    >
      <h3>Jahresausschüttung buchen</h3>
      <PayoutOverview
        v-if="payoutQuery.data"
        :payout="payoutQuery.data"
      />
      <form @submit.prevent="distributePayout">
        <div class="field">
          <label for="p-note">Notiz</label>
          <input
            id="p-note"
            v-model="payout.note"
          >
        </div>
        <label class="checkbox">
          <input
            v-model="payout.confirm"
            type="checkbox"
          >
          Ja, ausschütten — danach sind nur noch Korrekturen mit Begründung möglich.
        </label>
        <p class="state note">
          Alle Gewinne des Jahres werden gleichmäßig auf die aktiven Teilnehmer verteilt —
          unabhängig davon, wie viele Perioden jemand gespielt hat. Wer inaktiv ist, wird nur
          an den Ziehungen der Scheine beteiligt, auf denen er stand. Offene Gebühren werden
          vom Anteil abgezogen. Möglich erst, wenn das Tippjahr abgeschlossen ist und alle
          Ziehungen ausgewertet sind.
        </p>
        <button
          class="btn-danger"
          :disabled="!payout.confirm || payoutCmd.pending || !payoutQuery.data?.ready"
          type="submit"
        >
          {{ payoutCmd.pending ? 'Wird gesendet …' : 'Ausschüttung buchen' }}
        </button>
        <CommandFeedback :command="payoutCmd" />
      </form>
    </div>
  </template>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import CommandFeedback from '@/components/CommandFeedback.vue'
import PayoutCorrection from '@/components/PayoutCorrection.vue'
import PayoutOverview from '@/components/PayoutOverview.vue'
import TicketFields from '@/components/TicketFields.vue'
import TicketList from '@/components/TicketList.vue'
import TippYearChecklist from '@/components/TippYearChecklist.vue'
import TippYearStatusSelect from '@/components/TippYearStatusSelect.vue'
import TippYearSuccessor from '@/components/TippYearSuccessor.vue'
import api from '@/services/api'
import { useCommand, useQuery } from '@/composables/useCommand'
import { formatAmount, formatDate } from '@/support/format'
import { emptyTicket, ticketPayload } from '@/support/ticket'

/**
 * One tipp year, at its own address.
 *
 * This used to open underneath the list: a click on a row unfolded the
 * checklist, the periods and two forms below twenty other years, with nothing
 * in the URL to say which year one was looking at. A page of its own is what a
 * link can point at, a browser can go back from and a bookmark can keep.
 */
const route = useRoute()

const tippYearId = computed(() => Number(route.params.tippYearId))

const years = useQuery()
const periods = useQuery()
const people = useQuery()
const payoutQuery = useQuery()
const tickets = useQuery()

const submitTicketCmd = useCommand()
const payoutCmd = useCommand()

// There is no endpoint for a single tipp year - the list is the read model,
// and picking out of it costs one request either way.
const year = computed(() =>
  (years.data?.tippYears ?? []).find(candidate => candidate.tippYearId === tippYearId.value) ?? null
)

const betPeriods = computed(() => periods.data?.betPeriods ?? [])
const participants = computed(() => people.data?.participants ?? [])

// B-18 allows exactly one running year at a time; the checklist uses this to
// say *why* a start is unavailable rather than leaving a button that 409s.
const runningYear = computed(() =>
  (years.data?.tippYears ?? []).find(candidate => candidate.status === 'running') ?? null
)

const newTicket = ref(emptyTicket())
const payout = reactive({ confirm: false, note: '' })

function reload() {
  return Promise.all([
    years.load(() => api.admin.getTippYears()),
    periods.load(() => api.admin.getBetPeriods(tippYearId.value)),
    payoutQuery.load(() => api.admin.getPayout(tippYearId.value)),
    tickets.load(() => api.getTickets(tippYearId.value))
  ])
}

/**
 * Every command below refreshes the page afterwards.
 *
 * The API answers 202 and describes the write as asynchronous, but it runs
 * synchronously: when the response arrives, the read models are already
 * current, so re-reading immediately is safe rather than a race.
 */
async function submitTicket() {
  const accepted = await submitTicketCmd.run(
    key => api.admin.submitTicket(tippYearId.value, ticketPayload(newTicket.value), key)
  )

  if (accepted) {
    await reload()
  }
}

async function distributePayout() {
  const accepted = await payoutCmd.run(key => api.admin.distributePayout(tippYearId.value, {
    confirm: payout.confirm,
    ...(payout.note === '' ? {} : { note: payout.note })
  }, key))

  if (accepted) {
    payout.confirm = false
    await reload()
  }
}

// The route parameter can change without the component being torn down - two
// years are the same page to the router.
watch(tippYearId, reload)

onMounted(() => {
  reload()
  // The checklist offers these for "Teilnehmer aufnehmen", so only the ones
  // still playing (B-25) - B-11 refuses the others anyway.
  people.load(() => api.admin.getParticipants('active'))
})
</script>

<style scoped>
.back {
  margin-bottom: 0.5rem;
  font-size: 0.875rem;
}

.header-actions {
  display: flex;
  align-items: center;
  gap: 0.75rem;
}

.list-title {
  color: var(--gray-900);
  font-size: 1.125rem;
  margin-bottom: 0.75rem;
}

.section-title {
  color: var(--gray-900);
  font-size: 1.25rem;
  margin: 2rem 0 1rem;
  padding-top: 1rem;
  border-top: 2px solid var(--gray-300);
}
</style>
